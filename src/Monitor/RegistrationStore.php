<?php

namespace App\Monitor;

use App\Monitor\Storage\JsonFileStore;

/**
 * Services registered by the healthcheck SDK (contract: healthcheck-sdk schema/registration.schema.json),
 * one JSON file per client in var/monitor/registrations/. Idempotent: same client + URL = same service.
 */
final class RegistrationStore
{
    public const MAX_PER_CLIENT = 200;

    public function __construct(private readonly JsonFileStore $files)
    {
    }

    /** Scheme and host lowercase, default port, fragment and trailing slash dropped: the same address is always the same key. */
    public static function normalizeUrl(string $url): string
    {
        $p = parse_url(trim($url));
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return strtolower(trim($url));
        }
        $scheme = strtolower($p['scheme']);
        $port = $p['port'] ?? null;
        if (('http' === $scheme && 80 === $port) || ('https' === $scheme && 443 === $port)) {
            $port = null;
        }
        $path = rtrim($p['path'] ?? '', '/');

        return $scheme . '://' . strtolower($p['host']) . (null !== $port ? ':' . $port : '') . $path
            . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    public static function idFor(string $url): string
    {
        return 'sdk-' . substr(hash('sha256', self::normalizeUrl($url)), 0, 12);
    }

    /**
     * Same client + normalized URL = same service (never duplicated). A service re-registered under a new URL with
     * the same name and environment is a migration: the old record is replaced (registered_at is kept).
     *
     * @param array{url: string, name: string, version?: string, environment?: string, sdk?: array{name: string, version: string}} $payload
     * @return array{id: string, created: bool, migrated: bool}
     */
    public function register(string $client, array $payload): array
    {
        $id = self::idFor($payload['url']);
        $created = false;
        $migrated = false;
        $this->files->update('registrations', $client, function (array $all) use (&$id, $payload, &$created, &$migrated): array {
            $now = date(DATE_ATOM);
            $norm = self::normalizeUrl($payload['url']);
            $previous = null;
            foreach ($all as $key => $r) {
                // Records saved before normalization keep their id; match them by normalized URL.
                if (self::normalizeUrl((string) ($r['url'] ?? '')) === $norm) {
                    $id = (string) $key;
                    $previous = $r;
                    break;
                }
            }
            if (null === $previous) {
                foreach ($all as $key => $r) {
                    if (strtolower((string) ($r['name'] ?? '')) === strtolower($payload['name'])
                        && (string) ($r['environment'] ?? '') === (string) ($payload['environment'] ?? '')) {
                        $previous = $r;
                        unset($all[$key]);
                        $migrated = true;
                        break;
                    }
                }
            }
            $created = null === $previous;
            if ($created && count($all) >= self::MAX_PER_CLIENT) {
                throw new \OverflowException('Too many registered services for this client.');
            }
            $all[$id] = [
                'id' => $id,
                'url' => $payload['url'],
                'name' => $payload['name'],
                'version' => $payload['version'] ?? null,
                'environment' => $payload['environment'] ?? null,
                'sdk' => $payload['sdk'] ?? null,
                'registered_at' => $previous['registered_at'] ?? $now,
                'updated_at' => $now,
            ];

            return $all;
        });

        return ['id' => $id, 'created' => $created, 'migrated' => $migrated];
    }

    /** @return array<string, array<string, mixed>> */
    public function forClient(string $client): array
    {
        return $this->files->read('registrations', $client);
    }

    public function remove(string $client, string $id): void
    {
        $this->files->update('registrations', $client, static function (array $all) use ($id): array {
            unset($all[$id]);

            return $all;
        });
    }
}
