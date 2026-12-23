<?php

declare(strict_types=1);

namespace NocStatus\Tests;

/**
 * api/noc-notifications/: read and switch Nagios' global notifications.
 */
final class NotificationsTest extends ApiTestCase
{
    public function testReadState(): void
    {
        $this->writeStatus([], [], false);

        $r = $this->request('GET', 'noc-notifications');

        self::assertSame(200, $r['status']);
        self::assertSame([
            'success' => true,
            'notifications_enabled' => false,
            'authenticated' => false,
            'username' => '',
        ], $r['json']);
    }

    public function testReadStateShowsTheUser(): void
    {
        $r = $this->request('GET', 'noc-notifications', null, 'alice');

        self::assertTrue($r['json']['notifications_enabled']);
        self::assertTrue($r['json']['authenticated']);
        self::assertSame('alice', $r['json']['username']);
    }

    public function testStatusFileWithoutProgramStatusIsAServerError(): void
    {
        file_put_contents(self::statusFilePath(), "info {\n\tversion=4.5.0\n\t}\n");

        $r = $this->request('GET', 'noc-notifications');

        self::assertSame(500, $r['status']);
        self::assertSame(['error' => 'Unable to read notification state'], $r['json']);
    }

    public function testOnlyGetAndPostAreAllowed(): void
    {
        $r = $this->request('PUT', 'noc-notifications', ['enabled' => true], 'alice');

        self::assertSame(405, $r['status']);
        self::assertSame('GET, POST', $r['headers']['allow']);
    }

    public function testChangingRequiresAuthentication(): void
    {
        $r = $this->request('POST', 'noc-notifications', ['enabled' => false, 'reason' => 'x']);

        self::assertSame(401, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testJsonContentTypeIsRequired(): void
    {
        $r = $this->request('POST', 'noc-notifications', null, 'alice', ['Content-Type' => 'text/plain'], '{}');

        self::assertSame(415, $r['status']);
    }

    public function testEnabledMustBeBoolean(): void
    {
        $r = $this->request('POST', 'noc-notifications', ['enabled' => 'off'], 'alice');

        self::assertSame(400, $r['status']);
        self::assertSame(['error' => 'enabled must be boolean'], $r['json']);
    }

    public function testDisablingRequiresAReason(): void
    {
        $r = $this->request('POST', 'noc-notifications', ['enabled' => false], 'alice');

        self::assertSame(400, $r['status']);
        self::assertSame(['error' => 'reason is required'], $r['json']);
        self::assertSame('', $this->writtenCommand());
        self::assertSame([], $this->auditLines());
    }

    public function testReasonCannotInjectACommand(): void
    {
        $r = $this->request('POST', 'noc-notifications', [
            'enabled' => false,
            'reason' => 'x;SHUTDOWN_PROGRAM',
        ], 'alice');

        self::assertSame(400, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testNoCommandWhenStateIsAlreadyRight(): void
    {
        $r = $this->request('POST', 'noc-notifications', ['enabled' => true], 'alice');

        self::assertSame(200, $r['status']);
        self::assertFalse($r['json']['changed']);
        self::assertTrue($r['json']['notifications_enabled']);
        self::assertSame('', $this->writtenCommand());
        self::assertSame([], $this->auditLines());
    }

    public function testEnableIsConfirmedOnceNagiosUpdatesTheStatusFile(): void
    {
        $this->writeStatus([], [], false);
        $this->updateStatusFileLater(self::statusDat([], [], true), 300);

        $before = time();
        $r = $this->request('POST', 'noc-notifications', ['enabled' => true], 'alice');

        self::assertSame(200, $r['status']);
        self::assertSame([
            'success' => true,
            'notifications_enabled' => true,
            'changed' => true,
            'authenticated' => true,
            'username' => 'alice',
        ], $r['json']);
        $this->assertCommand('ENABLE_NOTIFICATIONS;alice', $before);
        self::assertSame(['notifications ENABLED by alice (from 127.0.0.1)'], $this->auditLines());
    }

    /**
     * Nagios never picks the command up here, so the API gives up after
     * polling status.dat for about five seconds and answers 202.
     */
    public function testDisableIsPendingWhenNagiosDoesNotConfirm(): void
    {
        $before = time();
        $r = $this->request('POST', 'noc-notifications', [
            'enabled' => false,
            'reason' => "Planned\nmaintenance",
        ], 'alice');

        self::assertSame(202, $r['status']);
        self::assertTrue($r['json']['pending']);
        self::assertFalse($r['json']['notifications_enabled']);
        self::assertTrue($r['json']['confirmed_notifications_enabled']);
        $this->assertCommand('DISABLE_NOTIFICATIONS;alice;Notifications disabled: Planned maintenance', $before);
        self::assertSame(
            ['notifications DISABLED by alice, reason: Planned maintenance (from 127.0.0.1)'],
            $this->auditLines()
        );
    }

    /**
     * Rewrite the status file from a separate process after $delayMs, as
     * Nagios would after processing the command.
     */
    private function updateStatusFileLater(string $content, int $delayMs): void
    {
        $code = sprintf(
            'usleep(%d); file_put_contents(%s, %s);',
            $delayMs * 1000,
            var_export(self::statusFilePath(), true),
            var_export($content, true)
        );

        $proc = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
        self::assertIsResource($proc);
    }
}
