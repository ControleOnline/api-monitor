<?php

namespace App\Tests\Monitor;

use App\Monitor\Checker;
use App\Monitor\ContractValidator;
use App\Monitor\WebhookTargets;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class WebhookCheckTest extends TestCase
{
    public function testBuiltInTargetsCoverIfoodAnd99FoodWithConfigurableThresholds(): void
    {
        $targets = WebhookTargets::fromEnv([]);
        self::assertCount(2, $targets);
        self::assertSame('webhook-ifood', $targets[0]->id);
        self::assertSame(900, $targets[0]->webhookMaxAgeSeconds);
        self::assertSame('https://api.controleonline.com/webhook/health/ifood', $targets[0]->url);
        self::assertSame('webhook-99food', $targets[1]->id);
        self::assertSame(86400, $targets[1]->webhookMaxAgeSeconds);

        $custom = WebhookTargets::fromEnv([
            'MONITOR_WEBHOOK_IFOOD_MAX_AGE_SECONDS' => '120',
            'MONITOR_WEBHOOK_CLIENT' => 'acme',
        ]);
        self::assertSame(120, $custom[0]->webhookMaxAgeSeconds);
        self::assertSame('acme', $custom[0]->client);

        self::assertSame([], WebhookTargets::fromEnv(['MONITOR_WEBHOOK_ENABLED' => '0']));
    }

    public function testAbsenceBeyondThresholdIsDownAndRecentReceiptIsUp(): void
    {
        $target = WebhookTargets::fromEnv(['MONITOR_WEBHOOK_IFOOD_MAX_AGE_SECONDS' => '900'])[0];
        $json = static fn (array $data, int $status = 200) => new Response($status, ['Content-Type' => 'application/json'], json_encode($data));
        $mock = new MockHandler([
            $json(['integration' => 'ifood', 'status' => 'ok', 'event_type' => 'KEEPALIVE', 'last_received_at' => '2026-12-19T12:00:00-03:00', 'age_seconds' => 60, 'max_age_seconds' => 900]),
            $json(['integration' => 'ifood', 'status' => 'down', 'event_type' => 'KEEPALIVE', 'last_received_at' => '2026-12-19T10:00:00-03:00', 'age_seconds' => 7200, 'max_age_seconds' => 900], 503),
            $json(['integration' => 'ifood', 'status' => 'down', 'last_received_at' => null, 'age_seconds' => null, 'max_age_seconds' => 900, 'error' => 'no webhook received yet'], 503),
        ]);
        $checker = new Checker(new ContractValidator(), HandlerStack::create($mock), 'test');

        $result = $checker->check([$target])[$target->key()];
        self::assertTrue($result->ok);
        self::assertSame(60, $result->metrics['age_seconds']);

        $result = $checker->check([$target])[$target->key()];
        self::assertFalse($result->ok);
        self::assertStringContainsString('sem recebimento há 7200s', (string) $result->error);
        self::assertSame('2026-12-19T10:00:00-03:00', $result->metrics['last_received_at']);

        $result = $checker->check([$target])[$target->key()];
        self::assertFalse($result->ok);
        self::assertStringContainsString('nenhum webhook recebido ainda', (string) $result->error);
    }
}
