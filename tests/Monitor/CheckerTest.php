<?php

namespace App\Tests\Monitor;

use App\Monitor\Checker;
use App\Monitor\ContractValidator;
use App\Monitor\Target;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class CheckerTest extends TestCase
{
    public function testConnectionFailureIsRecheckedBeforeItCounts(): void
    {
        $mock = new MockHandler([$this->reset(), new Response(200)]);
        $result = $this->check($mock);

        self::assertTrue($result->ok);
        self::assertSame(200, $result->httpStatus);
        self::assertCount(0, $mock);
    }

    public function testConnectionFailureTwiceIsReportedWithTheCurlCode(): void
    {
        $result = $this->check(new MockHandler([$this->reset(), $this->reset()]));

        self::assertFalse($result->ok);
        self::assertSame('connection failed (cURL 35)', $result->error);
    }

    public function testNoRecheckWithoutTimeLeft(): void
    {
        $mock = new MockHandler([$this->reset(), new Response(200)]);

        self::assertFalse($this->check($mock, microtime(true) + 5)->ok);
        self::assertCount(1, $mock);
    }

    public function testHttpErrorIsNotRechecked(): void
    {
        $mock = new MockHandler([new Response(500), new Response(200)]);

        self::assertSame('unexpected HTTP 500', $this->check($mock)->error);
        self::assertCount(1, $mock);
    }

    public function testResponseTimeIsMeasured(): void
    {
        $slow = static function () {
            usleep(20_000);

            return new Response(200);
        };

        self::assertGreaterThanOrEqual(20, $this->check(new MockHandler([$slow]))->responseMs);
    }

    public function testWebSocketHandshakeWith101IsUp(): void
    {
        $mock = new MockHandler([new Response(101)]);
        $result = $this->check($mock, null, 'WS');

        self::assertTrue($result->ok);
        self::assertSame(101, $result->httpStatus);
        $seen = $mock->getLastRequest();
        self::assertSame('GET', $seen->getMethod());
        self::assertSame('websocket', $seen->getHeaderLine('Upgrade'));
        self::assertSame('Upgrade', $seen->getHeaderLine('Connection'));
        self::assertSame('13', $seen->getHeaderLine('Sec-WebSocket-Version'));
        self::assertSame(16, strlen(base64_decode($seen->getHeaderLine('Sec-WebSocket-Key'), true)));
    }

    public function testWebSocketBadGatewayAndPlain200AreDown(): void
    {
        foreach ([502, 200] as $status) {
            $result = $this->check(new MockHandler([new Response($status)]), null, 'WS');
            self::assertFalse($result->ok);
            self::assertSame($status, $result->httpStatus);
        }
    }

    public function testWebSocketTimeoutIsRecheckedLikeOtherChecks(): void
    {
        $timeout = new ConnectException('cURL error 28: Operation timed out', new Request('GET', 'https://acme.test/'), null, ['errno' => 28]);
        $mock = new MockHandler([$timeout, new Response(101)]);

        self::assertTrue($this->check($mock, null, 'WS')->ok);
        self::assertCount(0, $mock);

        $result = $this->check(new MockHandler([$timeout, $timeout]), null, 'WS');
        self::assertFalse($result->ok);
        self::assertSame('timeout (cURL 28)', $result->error);
    }

    private function check(MockHandler $mock, ?float $deadline = null, string $method = 'GET'): \App\Monitor\CheckResult
    {
        $target = new Target('acme', 'site', 'Site', 'https://acme.test/', 'admin', $method);
        $checker = new Checker(new ContractValidator(), HandlerStack::create($mock));

        return $checker->check([$target], $deadline)[$target->key()];
    }

    private function reset(): ConnectException
    {
        return new ConnectException('cURL error 35: Recv failure', new Request('GET', 'https://acme.test/'), null, ['errno' => 35]);
    }
}
