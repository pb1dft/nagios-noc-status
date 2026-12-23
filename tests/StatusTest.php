<?php

declare(strict_types=1);

namespace NocStatus\Tests;

/**
 * api/noc-status/: dashboard totals and the list of unhandled problems.
 */
final class StatusTest extends ApiTestCase
{
    public function testTotalsCountEveryHostAndService(): void
    {
        $this->writeStatus(
            [
                self::host('up1'),
                self::host('up2'),
                self::host('down1', 1),
                self::host('unreach1', 2),
                self::host('new1', 0, ['has_been_checked' => 0]),
            ],
            [
                self::service('up1', 'OK', 0),
                self::service('up1', 'WARN', 1),
                self::service('up1', 'CRIT', 2),
                self::service('up1', 'UNKN', 3),
                self::service('up1', 'NEW', 0, ['has_been_checked' => 0]),
                // counted even though its host is DOWN
                self::service('down1', 'CRIT', 2),
            ]
        );

        $r = $this->request('GET', 'noc-status');

        self::assertSame(200, $r['status']);
        self::assertSame(['up' => 2, 'down' => 1, 'unreachable' => 1, 'pending' => 1], $r['json']['hosts']);
        self::assertSame(
            ['ok' => 1, 'warning' => 1, 'unknown' => 1, 'critical' => 2, 'pending' => 1],
            $r['json']['services']
        );
    }

    public function testHandledProblemsAreNotListed(): void
    {
        $this->writeStatus(
            [
                self::host('web1'),
                self::host('acked', 1, ['problem_has_been_acknowledged' => 1]),
                self::host('maint', 1, ['scheduled_downtime_depth' => 1]),
                self::host('new1', 1, ['has_been_checked' => 0]),
            ],
            [
                self::service('web1', 'HTTP', 0),
                self::service('web1', 'Acked', 2, ['problem_has_been_acknowledged' => 1]),
                self::service('web1', 'Maint', 2, ['scheduled_downtime_depth' => 2]),
                self::service('web1', 'Pending', 2, ['has_been_checked' => 0]),
            ]
        );

        $r = $this->request('GET', 'noc-status');

        self::assertSame([], $r['json']['unhandled']);
    }

    public function testServiceProblemsOfHostsThatAreNotUpAreHidden(): void
    {
        $this->writeStatus(
            [self::host('down1', 1), self::host('pending1', 0, ['has_been_checked' => 0])],
            [
                self::service('down1', 'HTTP', 2),
                self::service('pending1', 'HTTP', 2),
                self::service('no-such-host', 'HTTP', 2),
            ]
        );

        $r = $this->request('GET', 'noc-status');

        self::assertSame(['host:down1'], self::keys($r['json']['unhandled']));
        self::assertSame(3, $r['json']['services']['critical']);
    }

    public function testProblemRecord(): void
    {
        $this->writeStatus(
            [self::host('web1')],
            [self::service('web1', 'Load', 1, [
                'state_type' => 0,
                'plugin_output' => 'WARNING - load average: 5.1 | load1=5.1;4;8',
                'last_check' => 1700000123,
            ])]
        );

        $r = $this->request('GET', 'noc-status');

        self::assertSame([[
            'type' => 'service',
            'host' => 'web1',
            'service' => 'Load',
            'state' => 'WARNING',
            'state_type' => 'SOFT',
            // only the first "=" separates key and value
            'message' => 'WARNING - load average: 5.1 | load1=5.1;4;8',
            'last_check' => 1700000123,
        ]], $r['json']['unhandled']);
    }

    public function testProblemsAreSortedBySeverityThenHardThenNewest(): void
    {
        $this->writeStatus(
            [
                self::host('web1'),
                self::host('down-old', 1, ['last_check' => 100]),
                self::host('unreach', 2, ['last_check' => 900]),
            ],
            [
                self::service('web1', 'unknown', 3, ['last_check' => 900]),
                self::service('web1', 'warning', 1, ['last_check' => 900]),
                self::service('web1', 'crit-soft-new', 2, ['state_type' => 0, 'last_check' => 900]),
                self::service('web1', 'crit-hard-new', 2, ['last_check' => 500]),
            ]
        );

        $r = $this->request('GET', 'noc-status');

        self::assertSame(
            [
                'service:web1/crit-hard-new',
                'host:down-old',
                'service:web1/crit-soft-new',
                'host:unreach',
                'service:web1/warning',
                'service:web1/unknown',
            ],
            self::keys($r['json']['unhandled'])
        );
    }

    public function testHostnameIsTheShortUppercaseName(): void
    {
        $r = $this->request('GET', 'noc-status');

        $expected = strtoupper(explode('.', (string)gethostname())[0]);
        self::assertSame($expected !== '' ? $expected : 'UNKNOWN', $r['json']['hostname']);
        self::assertEqualsWithDelta(time(), $r['json']['generated_at'], 5);
    }

    public function testUnreadableStatusFileIsAServerError(): void
    {
        unlink(self::statusFilePath());

        $r = $this->request('GET', 'noc-status');

        self::assertSame(500, $r['status']);
        self::assertTrue($r['json']['error']);
        self::assertStringStartsWith('Nagios status file is not readable', $r['json']['message']);
    }

    /**
     * @param list<array<string, mixed>> $problems
     *
     * @return list<string>
     */
    private static function keys(array $problems): array
    {
        return array_map(
            static fn (array $p): string => $p['type'] . ':' . $p['host']
                . ($p['service'] !== null ? '/' . $p['service'] : ''),
            $problems
        );
    }
}
