<?php

declare(strict_types=1);

namespace NocStatus\Tests;

/**
 * api/noc-auth/: login link and the dashboard's authentication check.
 */
final class AuthTest extends ApiTestCase
{
    public function testAuthCheckWithoutLogin(): void
    {
        $r = $this->request('GET', 'noc-auth', null, null, ['X-NOC-AUTH-CHECK' => '1']);

        self::assertSame(401, $r['status']);
        self::assertSame(['authenticated' => false], $r['json']);
        self::assertArrayNotHasKey('www-authenticate', $r['headers']);
    }

    /**
     * PHP fills PHP_AUTH_USER from any Authorization header, even when the web
     * server never checked the password. Only REMOTE_USER may count as a login.
     */
    public function testAuthCheckIgnoresUnverifiedBasicCredentials(): void
    {
        $r = $this->request('GET', 'noc-auth', null, null, [
            'X-NOC-AUTH-CHECK' => '1',
            'Authorization' => 'Basic ' . base64_encode('mallory:wrong'),
        ]);

        self::assertSame(401, $r['status']);
        self::assertSame(['authenticated' => false], $r['json']);
    }

    public function testLoginLinkIgnoresUnverifiedBasicCredentials(): void
    {
        $r = $this->request('GET', 'noc-auth', null, null, [
            'Authorization' => 'Basic ' . base64_encode('mallory:wrong'),
        ]);

        self::assertSame(401, $r['status']);
        self::assertSame('Basic realm="Nagios NOC"', $r['headers']['www-authenticate']);
    }

    public function testUnverifiedCredentialsCannotChangeNotifications(): void
    {
        $login = $this->request('GET', 'noc-auth', null, null, [
            'X-NOC-AUTH-CHECK' => '1',
            'Authorization' => 'Basic ' . base64_encode('mallory:wrong'),
        ]);
        $cookie = explode(';', $login['headers']['set-cookie'] ?? '')[0];

        $r = $this->request('POST', 'noc-notifications', ['enabled' => false, 'reason' => 'forged'], null, [
            'Cookie' => $cookie,
            'Authorization' => 'Basic ' . base64_encode('mallory:wrong'),
        ]);

        self::assertSame(401, $r['status']);
        self::assertSame('', $this->writtenCommand());
    }

    public function testAuthCheckWithRemoteUser(): void
    {
        $r = $this->request('GET', 'noc-auth', null, 'bob', ['X-NOC-AUTH-CHECK' => '1']);

        self::assertSame(['authenticated' => true, 'username' => 'bob'], $r['json']);
    }

    public function testSessionRemembersTheUser(): void
    {
        $login = $this->request('GET', 'noc-auth', null, 'alice', ['X-NOC-AUTH-CHECK' => '1']);
        $cookie = explode(';', $login['headers']['set-cookie'] ?? '')[0];
        self::assertStringStartsWith('PHPSESSID=', $cookie);

        $r = $this->request('GET', 'noc-auth', null, null, ['X-NOC-AUTH-CHECK' => '1', 'Cookie' => $cookie]);

        self::assertSame(200, $r['status']);
        self::assertSame(['authenticated' => true, 'username' => 'alice'], $r['json']);
    }

    public function testLoginLinkAsksForCredentials(): void
    {
        $r = $this->request('GET', 'noc-auth');

        self::assertSame(401, $r['status']);
        self::assertSame('Basic realm="Nagios NOC"', $r['headers']['www-authenticate']);
        self::assertSame('Authentication required.', $r['body']);
    }

    public function testLoginLinkReturnsToTheDashboard(): void
    {
        $r = $this->request('GET', 'noc-auth', null, 'alice');

        self::assertSame(302, $r['status']);
        self::assertSame('../../', $r['headers']['location']);
    }
}
