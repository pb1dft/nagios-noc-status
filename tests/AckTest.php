<?php

declare(strict_types=1);

namespace NocStatus\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * api/noc-ack/: acknowledge a host or service problem.
 */
final class AckTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->writeStatus(
            [
                self::host('web1', 1),
                self::host('db1'),
                self::host('down1', 1),
            ],
            [
                self::service('db1', 'MySQL', 2),
                self::service('down1', 'HTTP', 2),
            ]
        );
    }

    public function testHostAcknowledgement(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-ack', [
            'type' => 'host',
            'host' => 'web1',
            'comment' => 'Looking into it',
        ], 'alice');

        self::assertSame(200, $r['status']);
        self::assertSame([
            'success' => true,
            'authenticated' => true,
            'username' => 'alice',
            'persistent' => false,
            'message' => 'Problem acknowledged',
        ], $r['json']);
        $this->assertCommand('ACKNOWLEDGE_HOST_PROBLEM;web1;1;1;0;alice;Looking into it', $before);
    }

    public function testPersistentServiceAcknowledgement(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-ack', [
            'type' => 'service',
            'host' => 'db1',
            'service' => 'MySQL',
            'comment' => 'Disk full',
            'persistent' => true,
        ], 'bob');

        self::assertSame(200, $r['status']);
        self::assertTrue($r['json']['persistent']);
        $this->assertCommand('ACKNOWLEDGE_SVC_PROBLEM;db1;MySQL;1;1;1;bob;Disk full', $before);
    }

    public function testCommentIsSanitised(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-ack', [
            'type' => 'host',
            'host' => 'web1',
            'comment' => "line one\nline two; [9] SHUTDOWN_PROGRAM",
        ], 'alice');

        self::assertSame(200, $r['status']);
        $this->assertCommand(
            'ACKNOWLEDGE_HOST_PROBLEM;web1;1;1;0;alice;line one line two, [9] SHUTDOWN_PROGRAM',
            $before
        );
    }

    public function testOnlyPostIsAllowed(): void
    {
        $r = $this->request('GET', 'noc-ack', null, 'alice');

        self::assertSame(405, $r['status']);
        self::assertSame('POST', $r['headers']['allow']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testAuthenticationIsRequired(): void
    {
        $r = $this->request('POST', 'noc-ack', ['type' => 'host', 'host' => 'web1', 'comment' => 'x']);

        self::assertSame(401, $r['status']);
        self::assertSame(['error' => 'Authentication required'], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testJsonContentTypeIsRequired(): void
    {
        $r = $this->request('POST', 'noc-ack', null, 'alice', ['Content-Type' => 'text/plain'], '{}');

        self::assertSame(415, $r['status']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, ?string}>
     */
    public static function invalidRequests(): iterable
    {
        yield 'not JSON' => [null, 'not json'];
        yield 'unknown type' => [['type' => 'hostgroup', 'host' => 'web1', 'comment' => 'x'], null];
        yield 'missing host' => [['type' => 'host', 'comment' => 'x'], null];
        yield 'semicolon in host' => [['type' => 'host', 'host' => 'web1;x', 'comment' => 'x'], null];
        // a NUL inside the name (trim() already strips one at either end)
        yield 'null byte in host' => [['type' => 'host', 'host' => "we\0b1", 'comment' => 'x'], null];
        yield 'missing service' => [['type' => 'service', 'host' => 'db1', 'comment' => 'x'], null];
        yield 'semicolon in service' => [['type' => 'service', 'host' => 'db1', 'service' => 'My;SQL', 'comment' => 'x'], null];
        yield 'empty comment' => [['type' => 'host', 'host' => 'web1', 'comment' => '  '], null];
        yield 'comment too long' => [['type' => 'host', 'host' => 'web1', 'comment' => str_repeat('a', 2001)], null];
        yield 'persistent not boolean' => [['type' => 'host', 'host' => 'web1', 'comment' => 'x', 'persistent' => 'yes'], null];
    }

    /**
     * @param array<string, mixed>|null $json
     */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestIsRejected(?array $json, ?string $raw): void
    {
        $headers = $raw !== null ? ['Content-Type' => 'application/json'] : [];
        $r = $this->request('POST', 'noc-ack', $json, 'alice', $headers, $raw);

        self::assertSame(400, $r['status']);
        self::assertSame(['error' => 'Invalid acknowledgement request'], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testUnknownProblemIsNotFound(): void
    {
        $r = $this->request('POST', 'noc-ack', ['type' => 'host', 'host' => 'nope', 'comment' => 'x'], 'alice');

        self::assertSame(404, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    /**
     * @return iterable<string, array{array<string, string|int>, string}>
     */
    public static function notAcknowledgeable(): iterable
    {
        yield 'recovered' => [['current_state' => 0], 'Problem is no longer active'];
        yield 'soft state' => [['state_type' => 0], 'Only HARD problems can be acknowledged'];
        yield 'already acknowledged' => [['problem_has_been_acknowledged' => 1], 'Problem is already acknowledged'];
        yield 'in downtime' => [['scheduled_downtime_depth' => 1], 'Problem is in scheduled downtime'];
    }

    /**
     * @param array<string, string|int> $extra
     */
    #[DataProvider('notAcknowledgeable')]
    public function testProblemStateIsChecked(array $extra, string $error): void
    {
        $this->writeStatus([self::host('web1', 1, $extra)], []);

        $r = $this->request('POST', 'noc-ack', ['type' => 'host', 'host' => 'web1', 'comment' => 'x'], 'alice');

        self::assertSame(409, $r['status']);
        self::assertSame(['error' => $error], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testServiceOnHostThatIsNotUpIsRejected(): void
    {
        $r = $this->request('POST', 'noc-ack', [
            'type' => 'service',
            'host' => 'down1',
            'service' => 'HTTP',
            'comment' => 'x',
        ], 'alice');

        self::assertSame(409, $r['status']);
        self::assertSame(['error' => 'Service problem is suppressed because the host is not UP'], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testMissingCommandFileIsAServerError(): void
    {
        unlink(self::$commandFile);

        $r = $this->request('POST', 'noc-ack', ['type' => 'host', 'host' => 'web1', 'comment' => 'x'], 'alice');

        self::assertSame(500, $r['status']);
        self::assertSame(['error' => 'Unable to process acknowledgement request'], $r['json']);
        self::assertFileDoesNotExist(self::$commandFile);
    }
}
