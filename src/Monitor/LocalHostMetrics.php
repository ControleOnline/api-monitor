<?php

namespace App\Monitor;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Metrics of the host the monitor itself runs on (api-monitor#12): the gate is not a monitored service, so its disk
 * reached 99% without any alert. Returned in the same shape as the /health 1.1 metrics kept by the checks, so
 * HealthWarnings applies the same limits (disk 85% warning / 90% critical). Linux only; anything unreadable is null.
 */
class LocalHostMetrics
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $path,
        private readonly string $procDir = '/proc',
    ) {
    }

    /** @return array{disk: array<string, int|float|null>, memory: array<string, int|float|null>, cpu: array<string, int|float|null>} */
    public function read(): array
    {
        $total = @disk_total_space($this->path) ?: null;
        $free = @disk_free_space($this->path);
        $free = false === $free ? null : (int) $free;

        $mem = $this->meminfo();
        $memTotal = $mem['MemTotal'] ?? null;
        $memAvailable = $mem['MemAvailable'] ?? null;

        $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: null) : null;
        $cpus = $this->cpus();

        return [
            'disk' => [
                'used_percent' => $total && null !== $free ? round(($total - $free) / $total * 100, 1) : null,
                'free_bytes' => $free,
            ],
            'memory' => [
                'system_used_percent' => $memTotal && null !== $memAvailable ? round(($memTotal - $memAvailable) / $memTotal * 100, 1) : null,
                'swap_total_bytes' => isset($mem['SwapTotal']) ? $mem['SwapTotal'] * 1024 : null,
                'swap_used_bytes' => isset($mem['SwapTotal'], $mem['SwapFree']) ? ($mem['SwapTotal'] - $mem['SwapFree']) * 1024 : null,
            ],
            'cpu' => [
                'load_1m' => null === $load ? null : round((float) $load[0], 2),
                'load_percent' => null === $load || !$cpus ? null : round((float) $load[0] / $cpus * 100, 1),
            ],
        ];
    }

    /** @return array<string, int> values in kB */
    private function meminfo(): array
    {
        $out = [];
        foreach (@file($this->procDir . '/meminfo') ?: [] as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $out[$m[1]] = (int) $m[2];
            }
        }

        return $out;
    }

    private function cpus(): ?int
    {
        $n = preg_match_all('/^processor\s*:/m', (string) @file_get_contents($this->procDir . '/cpuinfo'));

        return $n ?: null;
    }
}
