<?php

namespace App\Tests\Monitor;

use App\Monitor\LocalHostMetrics;
use PHPUnit\Framework\TestCase;

final class LocalHostMetricsTest extends TestCase
{
    public function testReadsDiskMemoryAndLoadInTheHealthShape(): void
    {
        $proc = sys_get_temp_dir() . '/proc-' . bin2hex(random_bytes(4));
        mkdir($proc);
        file_put_contents($proc . '/meminfo', "MemTotal:       1000 kB\nMemFree:  100 kB\nMemAvailable:    250 kB\nSwapTotal: 200 kB\nSwapFree: 150 kB\n");
        file_put_contents($proc . '/cpuinfo', "processor\t: 0\nmodel name: x\n\nprocessor\t: 1\n");

        $m = (new LocalHostMetrics(sys_get_temp_dir(), $proc))->read();
        array_map('unlink', glob($proc . '/*'));
        rmdir($proc);

        self::assertSame(75.0, $m['memory']['system_used_percent']);
        self::assertSame(204800, $m['memory']['swap_total_bytes']);
        self::assertSame(51200, $m['memory']['swap_used_bytes']);
        self::assertIsFloat($m['disk']['used_percent']);
        self::assertIsInt($m['disk']['free_bytes']);
        self::assertSame(round(sys_getloadavg()[0] / 2 * 100, 1), $m['cpu']['load_percent']);
    }

    public function testUnreadableSourcesAreNull(): void
    {
        $m = (new LocalHostMetrics('/nonexistent-' . bin2hex(random_bytes(4)), '/nonexistent'))->read();

        self::assertNull($m['disk']['used_percent']);
        self::assertNull($m['memory']['system_used_percent']);
        self::assertNull($m['cpu']['load_percent']);
    }
}
