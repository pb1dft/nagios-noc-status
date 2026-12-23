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

    public function testAuthCheckWithBasicAuth(): void
    {
        $r = $this->request('GET', 'noc-auth', null, null, [
            'X-NOC-AUTH-CHECK' => '1',
            'Authorization' => 'Basic ' . base64_encode('alice:secret'),
        ]);

        self::assertSame(200, $r['status']);
        self::assertSame(['authenticated' => true, 'username' => 'alice'], $r['json']);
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
