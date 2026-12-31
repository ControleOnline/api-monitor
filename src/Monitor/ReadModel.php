<?php

namespace App\Monitor;

use App\Client\ClientCatalog;
use App\ClientDatabase\ClientServerCatalog;
use App\Entity\AlertPolicy;
use App\Entity\Company;
use App\Paperclip\IncidentReporter;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the admin (app-monitor), the MCP and external systems read about the services of a company: status of the
 * last checks, frequency, type, /health details of the server and their warnings, unmonitored services,
 * incidents. Same data the old Twig admin showed, as arrays.
 */
final class ReadModel
{
    public function __construct(
        private readonly StateStore $states,
        private readonly ClientServerCatalog $servers,
        private readonly ClientCatalog $catalog,
        private readonly TargetCollector $collector,
        private readonly Checker $checker,
        private readonly IncidentReporter $incidents,
        private readonly EntityManagerInterface $em,
        private readonly ServiceVisibilityStore $visibility,
    ) {
    }

    /** @return list<array<string, mixed>> services checked, DOWN first, then by name */
    public function services(Company $company): array
    {
        $limits = $this->thresholds($company);
        $unmonitored = array_column($this->unmonitored($company), null, 'id');
        $public = $this->visibility->publicIds($company);
        $services = [];
        foreach (array_diff_key($this->states->forClient($company->getSlug()), $unmonitored) as $id => $s) {
            $warnings = HealthWarnings::evaluate($s['metrics'] ?? null, $limits);
            $services[] = [
                'id' => (string) $id,
                'name' => $s['target']['name'] ?? (string) $id,
                'visibility' => in_array((string) $id, $public, true) ? 'public' : 'internal',
                'url' => $s['target']['url'] ?? null,
                'status' => $s['status'] ?? StateStore::UNKNOWN,
                'since' => self::time($s['since'] ?? null),
                'last_check_at' => self::time($s['last_check_at'] ?? null),
                'http_status' => $s['last_result']['http_status'] ?? null,
                'response_ms' => $s['last_result']['response_ms'] ?? null,
                'error' => $s['last_result']['error'] ?? null,
                'frequency_minutes' => max(1, (int) ceil(((int) ($s['target']['min_interval'] ?? 60)) / 60)),
                'type' => $s['target']['type'] ?? null,
                'contract' => (bool) ($s['target']['contract'] ?? false),
                'warnings' => count($warnings),
                'warning_level' => self::level($warnings),
            ];
        }
        usort($services, static fn (array $a, array $b) => [StateStore::DOWN !== $a['status'], $a['name']] <=> [StateStore::DOWN !== $b['status'], $b['name']]);

        return $services;
    }

    /** @return list<array<string, mixed>> services of the client database with monitored = 0 */
    public function unmonitored(Company $company): array
    {
        try {
            $list = $this->servers->unmonitored($company->getSlug());
        } catch (\Throwable) {
            return []; // client database down: the checked services are still listed
        }

        return array_values(array_map(static fn (array $s) => [
            'id' => $s['id'],
            'name' => $s['name'],
            'url' => \App\Alert\SafeText::url((string) $s['url']),
            'frequency_minutes' => max(1, (int) ($s['frequency'] ?? 1)),
            'type' => $s['type'] ?? null,
        ], $list));
    }

    /** @return array<string, mixed>|null full state of one service with its /health details and warnings */
    public function service(Company $company, string $id): ?array
    {
        $s = $this->states->forClient($company->getSlug())[$id] ?? null;
        if (null === $s) {
            return null;
        }
        $limits = $this->thresholds($company);
        $metrics = $s['metrics'] ?? null;

        return [
            'id' => $id,
            'name' => $s['target']['name'] ?? $id,
            'visibility' => in_array($id, $this->visibility->publicIds($company), true) ? 'public' : 'internal',
            'url' => $s['target']['url'] ?? null,
            'method' => $s['target']['method'] ?? 'GET',
            'type' => $s['target']['type'] ?? null,
            'contract' => (bool) ($s['target']['contract'] ?? false),
            'frequency_minutes' => max(1, (int) ceil(((int) ($s['target']['min_interval'] ?? 60)) / 60)),
            'status' => $s['status'] ?? StateStore::UNKNOWN,
            'since' => self::time($s['since'] ?? null),
            'failures' => (int) ($s['failures'] ?? 0),
            'last_check_at' => self::time($s['last_check_at'] ?? null),
            'last_result' => array_diff_key($s['last_result'] ?? [], ['metrics' => true]),
            'health' => $metrics,
            'warnings' => HealthWarnings::evaluate($metrics, $limits),
            'limits' => HealthWarnings::limits($limits),
            'history' => array_map(static fn (array $h) => ['at' => self::time($h['at'] ?? null)] + $h, array_values($s['history'] ?? [])),
            'alerts' => array_map(static fn (array $a) => ['at' => self::time($a['at'] ?? null)] + $a, array_values($s['alerts'] ?? [])),
            'incident' => $this->incidents->incidents()[$company->getSlug() . '/' . $id] ?? null,
        ];
    }

    /** @return list<array<string, mixed>> Paperclip incidents (open first), optionally of one company */
    public function incidents(?Company $company = null): array
    {
        $out = [];
        foreach ($this->incidents->incidents() as $key => $incident) {
            if (null !== $company && ($incident['client'] ?? null) !== $company->getSlug()) {
                continue;
            }
            $out[] = ['key' => $key, 'open' => empty($incident['recovered_at'])] + $incident;
        }
        usort($out, static fn (array $a, array $b) => [!$a['open'], -(int) ($a['opened_at'] ?? 0)] <=> [!$b['open'], -(int) ($b['opened_at'] ?? 0)]);

        return $out;
    }

    /**
     * Checks one service right now and returns the result, without touching its state, alerts or incidents
     * (the next /monitor/run does that). Null when the service is not checked (unknown or not monitored).
     *
     * @return array<string, mixed>|null
     */
    public function checkNow(Company $company, string $id): ?array
    {
        $targets = $this->collector->collect(array_intersect_key($this->catalog->all(), [$company->getSlug() => true]));
        foreach ($targets as $key => $target) {
            if ($target->client === $company->getSlug() && $target->id === $id) {
                $result = $this->checker->check([$target])[$key] ?? null;
                if (null === $result) {
                    return null;
                }
                $data = $result->toArray();

                return ['checked_at' => date(DATE_ATOM)] + $data + ['warnings' => HealthWarnings::evaluate($result->metrics, $this->thresholds($company))];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function thresholds(Company $company): ?array
    {
        $policy = $this->em->getRepository(AlertPolicy::class)->findOneBy(['company' => $company]);

        return $policy?->getHealthThresholds();
    }

    private static function time(mixed $ts): ?string
    {
        return is_int($ts) || is_float($ts) ? date(DATE_ATOM, (int) $ts) : null;
    }

    /** @param list<array{level: string}> $warnings */
    private static function level(array $warnings): ?string
    {
        $levels = array_column($warnings, 'level');

        return in_array('critical', $levels, true) ? 'critical' : ($levels ? 'warning' : null);
    }
}
