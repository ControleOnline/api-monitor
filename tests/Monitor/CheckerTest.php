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
