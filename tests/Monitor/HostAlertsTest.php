<?php

namespace App\Tests\Monitor;

use App\Alert\AiWebhookNotifier;
use App\Alert\AlertDispatcher;
use App\Alert\AlertRateLimiter;
use App\Alert\Channel\ChannelSender;
use App\Alert\CircuitBreaker;
use App\Alert\ConditionAlerts;
use App\Monitor\HealthWarnings;
use App\Monitor\HostAlerts;
use App\Monitor\LocalHostMetrics;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\GithubIssueClient;
use App\Security\SecretBox;
use App\Version;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Host alerts (api-monitor#13): load, memory and swap warnings reach the channels and, when critical, the SysAdmin. */
final class HostAlertsTest extends TestCase
{
    private string $dir;
    private JsonFileStore $files;
    /** @var list<string> */
    private array $subjects = [];
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/host-alerts-' . bin2hex(random_bytes(4));
        $this->files = new JsonFileStore($this->dir);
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

    public function testSwapIsAWarningWithTheDefaultLimits(): void
    {
        $w = HealthWarnings::evaluate(['memory' => ['swap_total_bytes' => 1000, 'swap_used_bytes' => 600]], null);
        self::assertSame('swap_used_percent', $w[0]['metric']);
        self::assertSame('warning', $w[0]['level']);
        self::assertSame([], HealthWarnings::evaluate(['memory' => ['swap_total_bytes' => 0, 'swap_used_bytes' => 0]], null));
        self::assertSame([], HealthWarnings::evaluate(['memory' => ['swap_used_bytes' => 64434176]], null), 'no total: no percentage');
    }

    public function testSwapLoadAndMemoryAlertOnceAndAnnounceTheReturn(): void
    {
        [$host, $dispatch] = $this->build([]);
        $this->metrics(['memory' => ['system_used_percent' => 92, 'swap_total_bytes' => 1000, 'swap_used_bytes' => 500], 'cpu' => ['load_percent' => 150]]);

        $out = $host([], $this->clients(), microtime(true) + 60);
        $host([], $this->clients(), microtime(true) + 60); // still on: silent
        $dispatch([], $this->clients(), microtime(true) + 60);

        self::assertSame(3, $out['host']['opened']);
        self::assertCount(3, $this->subjects);
        self::assertStringContainsString('ALERTA', $this->subjects[0]);

        $this->metrics(['memory' => ['system_used_percent' => 40, 'swap_total_bytes' => 1000, 'swap_used_bytes' => 10], 'cpu' => ['load_percent' => 20]]);
        $host([], $this->clients(), microtime(true) + 60);
        $dispatch([], $this->clients(), microtime(true) + 60);
        self::assertCount(6, $this->subjects);
        self::assertStringContainsString('NORMALIZADO', $this->subjects[5]);
    }

    public function testCriticalOpensOneGithubIssueForTheSysadminAndCommentsOnReturn(): void
    {
        [$host] = $this->build([new Response(201, [], '{"number":55}'), new Response(201, [], '{}')], true);
        $this->metrics(['memory' => ['swap_total_bytes' => 1000, 'swap_used_bytes' => 900]]);

        $first = $host([], $this->clients(), microtime(true) + 60);
        $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(1, $first['host']['issues']);
        self::assertSame(['agent:sysadmin'], json_decode((string) $this->history[0]['request']->getBody(), true)['labels']);

        $this->metrics(['memory' => ['swap_total_bytes' => 1000, 'swap_used_bytes' => 0]]);
        $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(['POST /repos/acme/ops/issues', 'POST /repos/acme/ops/issues/55/comments'], array_map(
            static fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(),
            $this->history,
        ));
    }

    public function testDiskWarnsAt85AndOpensOneSysadminIssueAt90ThenCommentsOnReturn(): void
    {
        [$host] = $this->build([new Response(201, [], '{"number":77}'), new Response(201, [], '{}')], true);

        $this->metrics(['disk' => ['used_percent' => 86]]);
        $out = $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(1, $out['host']['opened']);
        self::assertSame(0, $out['host']['issues'], '85%: warning, no issue');
        self::assertCount(0, $this->history);

        $this->metrics(['disk' => ['used_percent' => 91]]);
        $host([], $this->clients(), microtime(true) + 60);
        $host([], $this->clients(), microtime(true) + 60); // still critical: no second issue
        self::assertCount(1, $this->history);
        $sent = json_decode((string) $this->history[0]['request']->getBody(), true);
        self::assertSame(['agent:sysadmin'], $sent['labels']);
        self::assertStringContainsString('disco usado', mb_strtolower($sent['title']));

        $this->metrics(['disk' => ['used_percent' => 40]]);
        $host([], $this->clients(), microtime(true) + 60);
        self::assertSame('POST /repos/acme/ops/issues/77/comments', $this->history[1]['request']->getMethod() . ' ' . $this->history[1]['request']->getUri()->getPath());
    }

    public function testWarningOnlyAndDownServicesDoNotOpenIssuesOrAlert(): void
    {
        [$host, $dispatch] = $this->build([new Response(201, [], '{"number":1}')], true);
        $this->metrics(['cpu' => ['load_percent' => 120]]); // warning
        $out = $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(0, $out['host']['issues']);
        self::assertCount(0, $this->history);

        $this->metrics(['cpu' => ['load_percent' => 500]], 'down');
        $this->files->write('alerts', 'conditions', []);
        $out = $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(0, $out['host']['active']);
    }

    public function testCompanyLimitsOverrideTheDefaults(): void
    {
        [$host] = $this->build([]);
        $this->metrics(['cpu' => ['load_percent' => 120]]);
        $clients = $this->clients();
        $clients['acme']['alerts']['health_thresholds'] = ['cpu_load_percent' => ['warning' => 300, 'critical' => 400]];

        self::assertSame(0, $host([], $clients, microtime(true) + 60)['host']['active']);
    }

    public function testMonitorOwnHostDiskOpensIssueAtWarningEscalatesAndClearsOnlyBelow80(): void
    {
        $local = new class extends LocalHostMetrics {
            public float $disk = 50;

            public function __construct()
            {
            }

            public function read(): array
            {
                return ['disk' => ['used_percent' => $this->disk, 'free_bytes' => 1], 'memory' => [], 'cpu' => []];
            }
        };
        [$host] = $this->build([new Response(201, [], '{"number":90}'), new Response(201, [], '{}'), new Response(201, [], '{}')], true, $local);
        $this->files->write('state', 'acme', []);
        $calls = fn () => array_map(static fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $this->history);

        $local->disk = 86;
        $out = $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(1, $out['host']['issues'], 'own host: warning already opens the SysAdmin issue');
        self::assertStringContainsString('em atenção', json_decode((string) $this->history[0]['request']->getBody(), true)['title']);

        $local->disk = 92;
        $host([], $this->clients(), microtime(true) + 60);
        $host([], $this->clients(), microtime(true) + 60);
        self::assertSame(['POST /repos/acme/ops/issues', 'POST /repos/acme/ops/issues/90/comments'], $calls(), 'escalation comments once on the same issue');

        $local->disk = 82; // below 85 but above 80: hysteresis keeps it open
        $host([], $this->clients(), microtime(true) + 60);
        self::assertCount(2, $this->history);

        $local->disk = 79;
        $host([], $this->clients(), microtime(true) + 60);
        self::assertSame('POST /repos/acme/ops/issues/90/comments', $calls()[2]);
    }

    /** @param array<string, mixed> $metrics */
    private function metrics(array $metrics, string $status = 'up'): void
    {
        $this->files->write('state', 'acme', ['srv' => [
            'status' => $status, 'failures' => 0, 'alerts' => [], 'history' => [], 'metrics' => $metrics,
            'target' => ['name' => 'Servidor', 'url' => 'https://acme.test/health'],
        ]]);
    }

    /** @return array<string, array<string, mixed>> */
    private function clients(): array
    {
        return ['acme' => [
            'name' => 'Acme', 'ais' => [], 'monitors' => [],
            'alerts' => ['confirm_failures' => 2, 'notify_recovery' => true, 'min_seconds_between_alerts' => 1],
            'channels' => [['id' => 1, 'type' => 'email', 'enabled' => true]],
        ]];
    }

    /**
     * @param list<Response> $responses
     * @return array{0: HostAlerts, 1: AlertDispatcher}
     */
    private function build(array $responses, bool $githubOn = false, ?LocalHostMetrics $local = null): array
    {
        $subjects = &$this->subjects;
        $sender = new class($subjects) implements ChannelSender {
            /** @param list<string> $subjects */
            public function __construct(private array &$subjects)
            {
            }

            public static function type(): string
            {
                return 'email';
            }

            public function send(array $channel, string $subject, string $text, float $timeout): void
            {
                $this->subjects[] = $subject;
            }
        };
        $states = new StateStore($this->files);
        $dispatcher = new AlertDispatcher(
            [$sender],
            new AiWebhookNotifier(new SecretBox(SecretBox::generateKey()), 'm'),
            new AlertRateLimiter(new ArrayAdapter()),
            new CircuitBreaker($this->files),
            $states,
            $this->files,
            new Version($this->dir),
            'm',
        );
        $stack = \GuzzleHttp\HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $github = new GithubIssueClient($stack, $githubOn ? 'acme/ops' : '', $githubOn ? 'ghs_secret' : '');

        return [new HostAlerts($states, new ConditionAlerts($dispatcher, $this->files), $this->files, $github, $local), $dispatcher];
    }
}
