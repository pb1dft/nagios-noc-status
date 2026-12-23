<?php

declare(strict_types=1);

namespace NocStatus\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * End-to-end tests for the API endpoints.
 *
 * Each test class copies api/ to a temporary document root with its own
 * config.php, starts PHP's built-in web server on it and sends real HTTP
 * requests. The Nagios status file is generated per test and the Nagios
 * command pipe is replaced by a plain file, so the tests can check exactly
 * which external command an endpoint wrote.
 */
abstract class ApiTestCase extends TestCase
{
    private static string $root = '';
    private static string $baseUrl = '';

    /** @var resource|null */
    private static $server = null;

    protected static string $statusFile = '';
    protected static string $commandFile = '';
    protected static string $auditFile = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/noc-test-' . bin2hex(random_bytes(6));
        self::$statusFile = self::$root . '/status.dat';
        self::$commandFile = self::$root . '/nagios.cmd';
        self::$auditFile = self::$root . '/audit.log';

        self::copyDir(dirname(__DIR__) . '/api', self::$root . '/www/api');
        @unlink(self::$root . '/www/api/config.php');
        mkdir(self::$root . '/sessions');

        file_put_contents(
            self::$root . '/www/api/config.php',
            "<?php\n"
            . 'define(\'NAGIOS_STATUS_FILE\', ' . var_export(self::$statusFile, true) . ");\n"
            . 'define(\'NAGIOS_COMMAND_FILE\', ' . var_export(self::$commandFile, true) . ");\n"
            . 'define(\'NOC_AUDIT_LOG\', ' . var_export(self::$auditFile, true) . ");\n"
        );

        self::startServer();
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;
        self::removeDir(self::$root);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$commandFile, '');
        @unlink(self::$auditFile);
        $this->writeStatus([], []);
    }


    /* ================================================================
     * HTTP
     * ================================================================ */

    /**
     * Send a request to an endpoint, e.g. request('POST', 'noc-ack', [...], 'alice').
     *
     * @param array<string, mixed>|null $json    JSON body (sent as application/json)
     * @param array<string, string>     $headers extra request headers
     *
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    protected function request(
        string $method,
        string $endpoint,
        ?array $json = null,
        ?string $user = null,
        array $headers = [],
        ?string $rawBody = null
    ): array {
        if ($json !== null) {
            $rawBody = json_encode($json, JSON_THROW_ON_ERROR);
            $headers += ['Content-Type' => 'application/json'];
        }

        if ($user !== null) {
            $headers['X-Test-Remote-User'] = $user;
        }

        $headers['Connection'] = 'close';

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $rawBody ?? '',
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 30,
            ],
        ]);

        $fh = fopen(self::$baseUrl . '/api/' . $endpoint . '/', 'r', false, $context);

        if ($fh === false) {
            throw new RuntimeException("Request to $endpoint failed");
        }

        $meta = stream_get_meta_data($fh);
        $body = (string)stream_get_contents($fh);
        fclose($fh);

        /** @var list<string> $raw */
        $raw = $meta['wrapper_data'];
        preg_match('#^HTTP/\S+\s+(\d{3})#', $raw[0], $m);

        $responseHeaders = [];
        foreach (array_slice($raw, 1) as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $responseHeaders[strtolower($name)] = $value;
        }

        return [
            'status' => (int)$m[1],
            'headers' => $responseHeaders,
            'body' => $body,
            'json' => json_decode($body, true),
        ];
    }

    /**
     * The command the endpoint wrote to the (fake) Nagios command pipe,
     * without the trailing newline. Empty string when nothing was written.
     */
    protected function writtenCommand(): string
    {
        return rtrim((string)file_get_contents(self::$commandFile), "\n");
    }

    /**
     * Lines written to the audit log (NOC_AUDIT_LOG), without timestamps.
     *
     * @return list<string>
     */
    protected function auditLines(): array
    {
        if (!is_file(self::$auditFile)) {
            return [];
        }

        $lines = file(self::$auditFile, FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn (string $l): string => (string)preg_replace('/^\[[^\]]+\] /', '', $l), $lines);
    }

    /**
     * Assert that exactly one command was written and that it matches
     * "[<timestamp>] <expected>", with "{ts}" in $expected standing for that
     * same timestamp. The timestamp must lie between $before and now.
     */
    protected function assertCommand(string $expected, int $before): void
    {
        $written = $this->writtenCommand();

        self::assertMatchesRegularExpression('/^\[(\d+)\] [^\n]*$/', $written, 'one command line');
        preg_match('/^\[(\d+)\] /', $written, $m);
        $ts = (int)$m[1];

        self::assertGreaterThanOrEqual($before, $ts);
        self::assertLessThanOrEqual(time(), $ts);
        self::assertSame('[' . $ts . '] ' . str_replace('{ts}', (string)$ts, $expected), $written);
    }


    /* ================================================================
     * NAGIOS STATUS FILE
     * ================================================================ */

    /**
     * A hoststatus record: a checked HARD problem-free host unless overridden.
     *
     * @param array<string, string|int> $extra
     *
     * @return array<string, string|int>
     */
    protected static function host(string $name, int $state = 0, array $extra = []): array
    {
        return $extra + [
            'host_name' => $name,
            'has_been_checked' => 1,
            'current_state' => $state,
            'state_type' => 1,
            'problem_has_been_acknowledged' => 0,
            'scheduled_downtime_depth' => 0,
            'plugin_output' => $state === 0 ? 'PING OK' : 'PING CRITICAL - Packet loss = 100%',
            'last_check' => 1700000000,
        ];
    }

    /**
     * A servicestatus record: a checked HARD service unless overridden.
     *
     * @param array<string, string|int> $extra
     *
     * @return array<string, string|int>
     */
    protected static function service(string $host, string $name, int $state = 0, array $extra = []): array
    {
        return $extra + [
            'host_name' => $host,
            'service_description' => $name,
            'has_been_checked' => 1,
            'current_state' => $state,
            'state_type' => 1,
            'problem_has_been_acknowledged' => 0,
            'scheduled_downtime_depth' => 0,
            'plugin_output' => $state === 0 ? 'OK' : 'CRITICAL',
            'last_check' => 1700000000,
        ];
    }

    /**
     * @param list<array<string, string|int>> $hosts
     * @param list<array<string, string|int>> $services
     */
    protected function writeStatus(array $hosts, array $services, bool $notifications = true): void
    {
        file_put_contents(self::$statusFile, self::statusDat($hosts, $services, $notifications));
    }

    /**
     * Render a status.dat in the format Nagios Core writes it.
     *
     * @param list<array<string, string|int>> $hosts
     * @param list<array<string, string|int>> $services
     */
    protected static function statusDat(array $hosts, array $services, bool $notifications = true): string
    {
        $out = "info {\n\tcreated=1700000000\n\tversion=4.5.0\n\t}\n\n";
        $out .= "programstatus {\n\tnagios_pid=1234\n\tenable_notifications=" . ($notifications ? 1 : 0)
            . "\n\tactive_service_checks_enabled=1\n\t}\n\n";

        foreach (['hoststatus' => $hosts, 'servicestatus' => $services] as $type => $records) {
            foreach ($records as $record) {
                $out .= $type . " {\n";
                foreach ($record as $key => $value) {
                    $out .= "\t" . $key . '=' . $value . "\n";
                }
                $out .= "\t}\n\n";
            }
        }

        return $out;
    }

    protected static function statusFilePath(): string
    {
        return self::$statusFile;
    }


    /* ================================================================
     * SERVER AND FILES
     * ================================================================ */

    private static function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port');
        }
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        self::$baseUrl = 'http://127.0.0.1:' . $port;

        $command = [
            PHP_BINARY,
            '-d', 'session.save_path=' . self::$root . '/sessions',
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-S', '127.0.0.1:' . $port,
            '-t', self::$root . '/www',
            __DIR__ . '/router.php',
        ];

        $server = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', self::$root . '/server.log', 'a']],
            $pipes
        );

        if (!is_resource($server)) {
            throw new RuntimeException('Cannot start the PHP built-in server');
        }

        self::$server = $server;

        for ($i = 0; $i < 100; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($conn !== false) {
                fclose($conn);
                return;
            }
            usleep(50000);
        }

        throw new RuntimeException('PHP built-in server did not start: ' . @file_get_contents(self::$root . '/server.log'));
    }

    private static function copyDir(string $from, string $to): void
    {
        mkdir($to, 0777, true);

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            $target = $to . '/' . $items->getSubPathname();
            $item->isDir() ? mkdir($target) : copy((string)$item, $target);
        }
    }

    private static function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir((string)$item) : unlink((string)$item);
        }

        rmdir($dir);
    }
}
