<?php

namespace App\Monitor;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs HTTP checks concurrently with Guzzle (curl multi under the hood, no curl_* calls here).
 */
class Checker
{
    public const CONCURRENCY = 10;
    /** Pause before the single recheck of the targets that failed to connect. */
    private const RECHECK_DELAY = 1.0;

    /** Check type WebSocket: handshake only, HTTP 101 is up (the stored method is "WS"). */
    public const WEBSOCKET = 'WS';

    private readonly Client $http;

    public function __construct(
        private readonly ContractValidator $contract,
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
        #[Autowire(env: 'MONITOR_NAME')]
        string $monitorName = 'monitor',
    ) {
        $this->http = new Client([
            'http_errors' => false,
            'allow_redirects' => ['max' => 5],
            'headers' => ['User-Agent' => 'ControleOnline-Monitor/' . $monitorName],
        ] + (null === $handler ? [] : ['handler' => $handler]));
    }

    /**
     * Targets that failed to connect are checked once more before the failure counts: edge protections drop or reset
     * the first connection of an outside address, which is not an outage. Skipped when $deadline leaves no time.
     *
     * @param list<Target> $targets
     * @param float|null   $deadline microtime(true) limit of the cycle
     * @return array<string, CheckResult> keyed by Target::key()
     */
    public function check(array $targets, ?float $deadline = null): array
    {
        [$results, $recheck] = $this->pass($targets);
        if (!$recheck) {
            return $results;
        }
        $needed = self::RECHECK_DELAY + max(array_map(static fn (Target $t) => $t->timeout, $recheck)) + 1;
        if (null !== $deadline && $deadline - microtime(true) < $needed) {
            return $results;
        }
        usleep((int) (self::RECHECK_DELAY * 1_000_000));

        return array_replace($results, $this->pass($recheck)[0]);
    }

    /**
     * @param list<Target> $targets
     * @return array{0: array<string, CheckResult>, 1: list<Target>} results and the targets worth a recheck
     */
    private function pass(array $targets): array
    {
        $results = [];
        $recheck = [];
        $started = [];
        $requests = function () use ($targets, &$started) {
            foreach ($targets as $i => $target) {
                yield $i => function () use ($target, $i, &$started) {
                    $started[$i] = microtime(true);

                    return $this->http->sendAsync(new Request(self::WEBSOCKET === $target->method ? 'GET' : $target->method, $target->url, self::headers($target)), [
                        'timeout' => $target->timeout,
                        'connect_timeout' => min(5, $target->timeout),
                    ] + (self::WEBSOCKET === $target->method ? [
                        // After 101 cURL keeps waiting for a body that never ends (the socket is now the WebSocket):
                        // aborting on the headers is the "close right after the handshake" and saves the timeout.
                        'on_headers' => static function (mixed $response): void {
                            if ($response instanceof ResponseInterface && 101 === $response->getStatusCode()) {
                                throw new \RuntimeException('websocket handshake done');
                            }
                        },
                    ] : []));
                };
            }
        };

        // By reference: an arrow function would copy $started while it is still empty.
        $elapsed = static function (int $i) use (&$started): int {
            return (int) round((microtime(true) - ($started[$i] ?? microtime(true))) * 1000);
        };
        (new Pool($this->http, $requests(), [
            'concurrency' => self::CONCURRENCY,
            'fulfilled' => function (ResponseInterface $response, int $i) use ($targets, &$results, $elapsed) {
                $results[$targets[$i]->key()] = $this->evaluate($targets[$i], $response, $elapsed($i));
            },
            'rejected' => function (\Throwable $reason, int $i) use ($targets, &$results, &$recheck, $elapsed) {
                if (self::WEBSOCKET === $targets[$i]->method && $reason instanceof RequestException && 101 === $reason->getResponse()?->getStatusCode()) {
                    $results[$targets[$i]->key()] = $this->evaluate($targets[$i], $reason->getResponse(), $elapsed($i));

                    return;
                }
                if ($reason instanceof ConnectException && in_array($targets[$i]->method, ['GET', 'HEAD', self::WEBSOCKET], true)) {
                    $recheck[] = $targets[$i];
                }
                $results[$targets[$i]->key()] = new CheckResult(false, null, $elapsed($i), self::describe($reason));
            },
        ]))->promise()->wait();

        return [$results, $recheck];
    }

    /** @return array<string, string> */
    private static function headers(Target $target): array
    {
        if (self::WEBSOCKET === $target->method) {
            return [
                'Connection' => 'Upgrade',
                'Upgrade' => 'websocket',
                'Sec-WebSocket-Version' => '13',
                'Sec-WebSocket-Key' => base64_encode(random_bytes(16)),
            ];
        }

        return ['Accept' => $target->contract ? 'application/json' : '*/*'];
    }

    private function evaluate(Target $target, ResponseInterface $response, int $ms): CheckResult
    {
        $status = $response->getStatusCode();
        if (self::WEBSOCKET === $target->method) {
            // The handshake is the whole check: 101 means the WebSocket server is up; anything else (502 from the
            // proxy when the process is down, 200 from a plain site...) is a failure. The connection is not kept.
            return new CheckResult(101 === $status, $status, $ms, 101 === $status ? null : 'unexpected HTTP ' . $status . ' on WebSocket handshake');
        }
        $ok = in_array($status, $target->expectedStatus, true);
        $error = $ok ? null : 'unexpected HTTP ' . $status;

        if (null !== $target->webhookMaxAgeSeconds) {
            return $this->evaluateWebhook($target, $response, $ms, $status);
        }

        if (!$target->contract || 'HEAD' === $target->method) {
            return new CheckResult($ok, $status, $ms, $error);
        }

        $report = $this->contract->validate((string) $response->getBody());
        if (!$report['valid']) {
            return new CheckResult(false, $status, $ms, $error ?? 'invalid healthcheck contract', false);
        }
        if ('down' === $report['status']) {
            // The service answers but reports itself down (HTTP 503 in the contract).
            return new CheckResult(false, $status, $ms, 'service reports down', true, 'down', $report['metrics']);
        }
        if (503 === $status) {
            $ok = false;
        }

        return new CheckResult($ok, $status, $ms, $ok ? null : $error, true, $report['status'], $report['metrics']);
    }

    /**
     * Webhook receipt check (api-monitor#59): the health endpoint reports the last
     * authenticated webhook received. Absence beyond the threshold is DOWN even
     * when the endpoint itself answers (HTTP 503 from the endpoint also counts).
     */
    private function evaluateWebhook(Target $target, ResponseInterface $response, int $ms, int $status): CheckResult
    {
        $data = json_decode((string) $response->getBody(), true);
        $age = is_array($data) && is_numeric($data['age_seconds'] ?? null) ? (int) $data['age_seconds'] : null;
        $metrics = is_array($data) ? array_filter([
            'integration' => $data['integration'] ?? null,
            'event_type' => $data['event_type'] ?? null,
            'last_received_at' => $data['last_received_at'] ?? null,
            'age_seconds' => $age,
            'max_age_seconds' => $target->webhookMaxAgeSeconds,
        ], static fn ($v) => null !== $v) : null;

        if (200 !== $status) {
            $error = null === $age
                ? 'nenhum webhook recebido ainda (HTTP ' . $status . ')'
                : sprintf('webhook sem recebimento há %ds (limiar %ds, HTTP %d)', $age, $target->webhookMaxAgeSeconds, $status);

            return new CheckResult(false, $status, $ms, $error, true, 'down', $metrics);
        }
        if (null === $age) {
            return new CheckResult(false, $status, $ms, 'health do webhook sem age_seconds', false, null, $metrics);
        }
        if ($age > $target->webhookMaxAgeSeconds) {
            return new CheckResult(false, $status, $ms, sprintf('webhook sem recebimento há %ds (limiar %ds)', $age, $target->webhookMaxAgeSeconds), true, 'down', $metrics);
        }

        return new CheckResult(true, $status, $ms, null, true, 'ok', $metrics);
    }

    public static function describe(\Throwable $e): string
    {
        $errno = $e instanceof ConnectException || $e instanceof RequestException ? ($e->getHandlerContext()['errno'] ?? null) : null;

        return self::summary($e) . ($errno ? ' (cURL ' . (int) $errno . ')' : '');
    }

    private static function summary(\Throwable $e): string
    {
        return match (true) {
            $e instanceof ConnectException && str_contains(strtolower($e->getMessage()), 'timed out') => 'timeout',
            $e instanceof ConnectException => 'connection failed',
            $e instanceof RequestException && str_contains(strtolower($e->getMessage()), 'timed out') => 'timeout',
            $e instanceof RequestException => 'request failed',
            default => 'check failed',
        };
    }
}
