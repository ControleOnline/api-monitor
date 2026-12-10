<?php

namespace App\Tests\Monitor;

use App\Monitor\ContractValidator;
use App\Monitor\HealthWarnings;
use PHPUnit\Framework\TestCase;

final class HealthWarningsTest extends TestCase
{
    private const BODY_11 = '{"status":"ok","version":"1.2.3","timestamp":"2026-12-10T15:12:56Z","contract":"1.1",'
        . '"collected_at":"2026-12-10T15:12:56+00:00","collected_age_seconds":400,"host":{"os":"Linux","uptime_seconds":17485375},'
        . '"memory":{"system_used_percent":52.7,"swap_used_bytes":64434176},"cpu":{"cores":14,"load_percent":17.4,"iowait_percent":null},'
        . '"disk":{"used_percent":96,"read_bytes_per_second":null},'
        . '"logs":{"total_bytes":157684967,"items":{"app":{"bytes":157684967,"files":4,"largest_file_bytes":157653439,"truncated":false},"../x":{"bytes":1}}}}';

    public function testContract11KeepsServerDetails(): void
    {
        $report = (new ContractValidator())->validate(self::BODY_11);

        self::assertTrue($report['valid']);
        $m = $report['metrics'];
        self::assertSame('Linux', $m['host']['os']);
        self::assertNull($m['cpu']['iowait_percent']);
        self::assertSame(400, $m['collected_age_seconds']);
        self::assertSame('1.1', $m['contract']);
        self::assertSame(157684967, $m['logs']['items']['app']['bytes']);
        self::assertArrayNotHasKey('../x', $m['logs']['items'], 'item names are validated');
    }

    public function testDefaultLimitsFromTheSdkContract(): void
    {
        $metrics = (new ContractValidator())->validate(self::BODY_11)['metrics'];
        $warnings = array_column(HealthWarnings::evaluate($metrics, null), 'level', 'metric');

        self::assertSame(['disk_used_percent' => 'critical', 'collected_age_seconds' => 'warning'], $warnings);
    }

    public function testCompanyLimitsOverrideAndTurnOff(): void
    {
        $metrics = (new ContractValidator())->validate(self::BODY_11)['metrics'];
        $limits = HealthWarnings::sanitize([
            'disk_used_percent' => ['warning' => null, 'critical' => null],
            'log_bytes' => ['warning' => 100000000, 'critical' => ''],
        ]);
        $warnings = HealthWarnings::evaluate($metrics, $limits);

        self::assertSame(['collected_age_seconds', 'log_bytes'], array_column($warnings, 'metric'));
        self::assertSame('app', $warnings[1]['item']);
    }

    public function testInvalidLimitsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HealthWarnings::sanitize(['disk_used_percent' => ['warning' => 90, 'critical' => 80]]);
    }

    public function testContract10StillValid(): void
    {
        $report = (new ContractValidator())->validate('{"status":"degraded","version":"1","timestamp":"2026-12-10T00:00:00Z","disk":{"used_percent":10}}');

        self::assertTrue($report['valid']);
        self::assertSame([], HealthWarnings::evaluate($report['metrics'], null));
    }
}
