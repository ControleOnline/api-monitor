<?php

namespace App\Monitor;

use App\Monitor\Storage\JsonFileStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Dead-man switch, monitor side (agents-brain-community#394, api-monitor#14): every finished /monitor/run cycle stamps the time,
 * and GET /monitor/heartbeat answers 200 while the stamp is younger than MONITOR_HEARTBEAT_MAX_AGE seconds and 503
 * when it is older (or never written). An external checker (outside this host and outside Paperclip) polls that URL
 * and raises the alarm when it is not 200: a dead cron, a dead php-fpm (502) or a dead host all end up as "not 200".
 * Runs as RunCycle::afterChecks hook, so a cycle skipped by the lock does not count as a proof of life by itself.
 */
final class Heartbeat
{
    public function __construct(
        private readonly JsonFileStore $files,
        #[Autowire(env: 'int:MONITOR_HEARTBEAT_MAX_AGE')]
        private readonly int $maxAge = 600,
    ) {
    }

    /** @return array<string, mixed> RunCycle hook: nothing to add to the run summary */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $this->beat(time());

        return [];
    }

    public function beat(int $now): void
    {
        $this->files->write('monitor', 'heartbeat', ['last_run_at' => $now]);
    }

    /** @return array{ok: bool, last_run_at: int|null, age_seconds: int|null, max_age_seconds: int} */
    public function status(int $now): array
    {
        $last = $this->files->read('monitor', 'heartbeat')['last_run_at'] ?? null;
        $last = is_int($last) ? $last : null;
        $age = null === $last ? null : max(0, $now - $last);

        return ['ok' => null !== $age && $age <= $this->maxAge, 'last_run_at' => $last, 'age_seconds' => $age, 'max_age_seconds' => $this->maxAge];
    }
}
