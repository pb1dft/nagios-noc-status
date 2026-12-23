<?php

declare(strict_types=1);

namespace NocStatus\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * api/noc-recheck/: schedule an immediate forced check of a problem.
 */
final class RecheckTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->writeStatus(
            [self::host('web1', 1), self::host('db1')],
            [self::service('db1', 'MySQL', 2), self::service('db1', 'SSH')]
        );
    }

    public function testHostRecheck(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-recheck', ['type' => 'host', 'host' => 'web1'], 'alice');

        self::assertSame(200, $r['status']);
        self::assertSame([
            'success' => true,
            'authenticated' => true,
            'username' => 'alice',
            'message' => 'Problem recheck scheduled',
        ], $r['json']);
        $this->assertCommand('SCHEDULE_FORCED_HOST_CHECK;web1;{ts};1', $before);
    }

    public function testServiceRecheck(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-recheck', ['type' => 'service', 'host' => 'db1', 'service' => 'MySQL'], 'alice');

        self::assertSame(200, $r['status']);
        $this->assertCommand('SCHEDULE_FORCED_SVC_CHECK;db1;MySQL;{ts};1', $before);
    }

    public function testOnlyPostIsAllowed(): void
    {
        $r = $this->request('GET', 'noc-recheck', null, 'alice');

        self::assertSame(405, $r['status']);
        self::assertSame('POST', $r['headers']['allow']);
    }

    public function testAuthenticationIsRequired(): void
    {
        $r = $this->request('POST', 'noc-recheck', ['type' => 'host', 'host' => 'web1']);

        self::assertSame(401, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testJsonContentTypeIsRequired(): void
    {
        $r = $this->request('POST', 'noc-recheck', null, 'alice', ['Content-Type' => 'application/x-www-form-urlencoded'], 'type=host');

        self::assertSame(415, $r['status']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRequests(): iterable
    {
        yield 'unknown type' => [['type' => 'all', 'host' => 'web1']];
        yield 'missing host' => [['type' => 'host']];
        yield 'semicolon in host' => [['type' => 'host', 'host' => 'web1;SHUTDOWN_PROGRAM']];
        yield 'host too long' => [['type' => 'host', 'host' => str_repeat('h', 256)]];
        yield 'missing service' => [['type' => 'service', 'host' => 'db1']];
        yield 'semicolon in service' => [['type' => 'service', 'host' => 'db1', 'service' => 'a;b']];
    }

    /**
     * @param array<string, mixed> $json
     */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestIsRejected(array $json): void
    {
        $r = $this->request('POST', 'noc-recheck', $json, 'alice');

        self::assertSame(400, $r['status']);
        self::assertSame(['error' => 'Invalid recheck request'], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testUnknownProblemIsNotFound(): void
    {
        $r = $this->request('POST', 'noc-recheck', ['type' => 'service', 'host' => 'db1', 'service' => 'Nope'], 'alice');

        self::assertSame(404, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testOkTargetIsNotRechecked(): void
    {
        $r = $this->request('POST', 'noc-recheck', ['type' => 'service', 'host' => 'db1', 'service' => 'SSH'], 'alice');

        self::assertSame(409, $r['status']);
        self::assertSame(['error' => 'Problem is no longer active'], $r['json']);
        self::assertSame('', $this->writtenCommand());
    }
}
