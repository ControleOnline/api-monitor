<?php

namespace App\Tests\Monitor;

use App\Controller\MonitorHeartbeatController;
use App\Monitor\Heartbeat;
use App\Monitor\Storage\JsonFileStore;
use PHPUnit\Framework\TestCase;

/** Dead-man switch of the monitor (agents-brain-community#394): the heartbeat is fresh after a cycle and stale when the cron stops. */
final class HeartbeatTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/heartbeat-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->dir . '/*') ?: [] as $d) {
            @rmdir($d);
        }
        @rmdir($this->dir);
    }

    public function testNeverRanIsNotOk(): void
    {
        $s = (new Heartbeat(new JsonFileStore($this->dir), 600))->status(1000);
        self::assertFalse($s['ok']);
        self::assertNull($s['last_run_at']);
    }

    public function testFreshThenStale(): void
    {
        $h = new Heartbeat(new JsonFileStore($this->dir), 600);
        $h([], [], 0.0);
        $now = time();
        self::assertTrue($h->status($now + 599)['ok']);
        self::assertFalse($h->status($now + 601)['ok']);
        self::assertSame(601, $h->status($now + 601)['age_seconds']);
    }

    public function testEndpointAnswers200ThenSwitchesTo503(): void
    {
        $h = new Heartbeat(new JsonFileStore($this->dir), 600);
        $c = new MonitorHeartbeatController();
        self::assertSame(503, $c($h)->getStatusCode());
        $h([], [], 0.0);
        self::assertSame(200, $c($h)->getStatusCode());
        (new JsonFileStore($this->dir))->write('monitor', 'heartbeat', ['last_run_at' => time() - 3600]);
        self::assertSame(503, $c($h)->getStatusCode());
    }
}
