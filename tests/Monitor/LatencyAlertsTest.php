<?php

namespace App\Tests\Monitor;

use App\Alert\AiWebhookNotifier;
use App\Alert\AlertDispatcher;
use App\Alert\AlertRateLimiter;
use App\Alert\Channel\ChannelSender;
use App\Alert\CircuitBreaker;
use App\Alert\ConditionAlerts;
use App\Monitor\LatencyAlerts;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Security\SecretBox;
use App\Version;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Latency alert (api-monitor#13): real response_ms against a limit per service, one alert per change. */
final class LatencyAlertsTest extends TestCase
{
    private string $dir;
    /** @var list<array{subject: string, text: string}> */
    private array $sent = [];
    private JsonFileStore $files;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/latency-' . bin2hex(random_bytes(4));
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

    public function testResponseMsIsMeasuredNotZero(): void
    {
        $handler = new \GuzzleHttp\Handler\MockHandler([static function () {
            usleep(60_000);

            return new \GuzzleHttp\Psr7\Response(200);
        }]);
        $checker = new \App\Monitor\Checker(new \App\Monitor\ContractValidator(), \GuzzleHttp\HandlerStack::create($handler));
        $target = new \App\Monitor\Target('acme', 'site', 'Site', 'https://acme.test/', 'admin');

        self::assertGreaterThanOrEqual(50, $checker->check([$target])[$target->key()]->responseMs);
    }

    public function testParseLimits(): void
    {
        self::assertSame(['default' => 3000, 'acme/site' => 1500], LatencyAlerts::parse('default:3000, acme/site:1500,bad,x:0,y:abc'));
        self::assertSame([], LatencyAlerts::parse(''));
    }

    public function testSlowForTheConfirmedChecksAlertsOnceAndRecoveryAlertsOnce(): void
    {
        [$latency, $dispatch] = $this->build('acme/site:1000', 3);
        $this->state([2500, 2400, 2600]);

        $latency([], $this->clients(), microtime(true) + 60);
        $latency([], $this->clients(), microtime(true) + 60); // still slow: silent
        $dispatch([], $this->clients(), microtime(true) + 60);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('lento', $this->sent[0]['subject']);
        self::assertStringContainsString('2500 ms', $this->sent[0]['text']);
        self::assertStringContainsString('1000 ms', $this->sent[0]['text']);

        $this->state([200, 2400, 2600]); // back to normal
        $latency([], $this->clients(), microtime(true) + 60);
        $latency([], $this->clients(), microtime(true) + 60);
        $dispatch([], $this->clients(), microtime(true) + 60);
        self::assertCount(2, $this->sent);
        self::assertStringContainsString('NORMALIZADO', $this->sent[1]['subject']);
    }

    public function testOneSlowCheckOrNoLimitDoesNotAlert(): void
    {
        [$latency, $dispatch] = $this->build('acme/site:1000', 3);
        $this->state([2500, 300, 2600]);
        $latency([], $this->clients(), microtime(true) + 60);

        [$noLimit] = $this->build('', 3);
        $this->state([9000, 9000, 9000]);
        $noLimit([], $this->clients(), microtime(true) + 60);
        $dispatch([], $this->clients(), microtime(true) + 60);

        self::assertSame([], $this->sent);
    }

    public function testDefaultLimitCoversEveryService(): void
    {
        [$latency, $dispatch] = $this->build('default:500', 2);
        $this->state([800, 900]);
        $out = $latency([], $this->clients(), microtime(true) + 60);
        $dispatch([], $this->clients(), microtime(true) + 60);

        self::assertSame(1, $out['latency']['slow']);
        self::assertCount(1, $this->sent);
    }

    /** @param list<int> $ms newest first */
    private function state(array $ms): void
    {
        $this->files->write('state', 'acme', ['site' => [
            'status' => 'up', 'failures' => 0, 'alerts' => [],
            'target' => ['name' => 'Site', 'url' => 'https://acme.test/'],
            'history' => array_map(static fn (int $v) => ['at' => time(), 'ok' => true, 'http_status' => 200, 'response_ms' => $v], $ms),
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

    /** @return array{0: LatencyAlerts, 1: AlertDispatcher} */
    private function build(string $limits, int $confirm): array
    {
        $sent = &$this->sent;
        $sender = new class($sent) implements ChannelSender {
            /** @param list<array{subject: string, text: string}> $sent */
            public function __construct(private array &$sent)
            {
            }

            public static function type(): string
            {
                return 'email';
            }

            public function send(array $channel, string $subject, string $text, float $timeout): void
            {
                $this->sent[] = ['subject' => $subject, 'text' => $text];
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

        return [new LatencyAlerts($states, new ConditionAlerts($dispatcher, $this->files), $limits, $confirm), $dispatcher];
    }
}
