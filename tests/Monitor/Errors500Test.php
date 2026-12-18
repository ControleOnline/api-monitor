<?php

namespace App\Tests\Monitor;

use App\Monitor\ContractValidator;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\Errors500Reporter;
use App\Paperclip\IncidentReporter;
use App\Paperclip\PaperclipClient;
use App\Paperclip\PaperclipException;
use PHPUnit\Framework\TestCase;

final class Errors500Test extends TestCase
{
    private const OK = '{"status":"ok","version":"1","timestamp":"2026-12-18T10:05:00Z","errors_500":{"count":2,"last":["2026-12-18T10:00:00Z","bad","2026-12-17T09:00:00Z"]}}';
    private const SETTINGS = ['base_url' => 'http://p', 'key' => 'k', 'company_id' => 'c', 'agent_id' => 'a'];

    private string $dir;
    private JsonFileStore $files;
    private StateStore $states;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/errors500-' . bin2hex(random_bytes(4));
        $this->files = new JsonFileStore($this->dir);
        $this->states = new StateStore($this->files);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*/*') ?: []);
    }

    public function testValidatorKeepsOnlyWellFormedTimes(): void
    {
        $m = (new ContractValidator())->validate(self::OK)['metrics'];

        self::assertSame(['count' => 2, 'last' => ['2026-12-18T10:00:00Z', '2026-12-17T09:00:00Z']], $m['errors_500']);
    }

    public function testFieldAbsentOrMalformedKeepsCurrentBehaviour(): void
    {
        $v = new ContractValidator();

        self::assertNull($v->validate('{"status":"ok","version":"1","timestamp":"2026-12-18T10:05:00Z"}')['metrics']);
        self::assertNull($v->validate('{"status":"ok","version":"1","timestamp":"2026-12-18T10:05:00Z","errors_500":"x"}')['metrics']);
    }

    public function testOneIssuePerNewErrorAndNeverRepeated(): void
    {
        $this->state(['2026-12-18T10:00:00Z', '2026-12-17T09:00:00Z']);
        $paperclip = $this->createMock(PaperclipClient::class);
        $paperclip->expects(self::exactly(2))->method('createIssue')->willReturn(['id' => '1', 'identifier' => 'X-1']);
        $reporter = $this->reporter($paperclip);

        self::assertSame(['reported' => 1, 'failed' => 0], $reporter([], $this->clients(), microtime(true) + 60)['errors500']);
        self::assertSame(['reported' => 0], $reporter([], $this->clients(), microtime(true) + 60)['errors500']);

        $this->state(['2026-12-18T11:30:00Z', '2026-12-18T10:00:00Z']);
        self::assertSame(1, $reporter([], $this->clients(), microtime(true) + 60)['errors500']['reported']);
        self::assertSame(0, $reporter([], $this->clients(), microtime(true) + 60)['errors500']['reported']);
    }

    public function testPaperclipFailureIsRetriedNextRun(): void
    {
        $this->state(['2026-12-18T10:00:00Z']);
        $paperclip = $this->createStub(PaperclipClient::class);
        $calls = 0;
        $paperclip->method('createIssue')->willReturnCallback(function () use (&$calls) {
            if (1 === ++$calls) {
                throw new PaperclipException('down');
            }

            return ['id' => '1', 'identifier' => null];
        });
        $reporter = $this->reporter($paperclip);

        self::assertSame(1, $reporter([], $this->clients(), microtime(true) + 60)['errors500']['failed']);
        self::assertSame(1, $reporter([], $this->clients(), microtime(true) + 60)['errors500']['reported']);
    }

    public function testServiceWithoutTheFieldDoesNothing(): void
    {
        $this->files->write('state', 'acme', ['api' => ['metrics' => ['disk' => ['used_percent' => 1]]]]);
        $paperclip = $this->createMock(PaperclipClient::class);
        $paperclip->expects(self::never())->method('createIssue');

        self::assertSame(['reported' => 0], $this->reporter($paperclip)([], $this->clients(), microtime(true) + 60)['errors500']);
    }

    /** @param list<string> $last */
    private function state(array $last): void
    {
        $this->files->write('state', 'acme', ['api' => ['target' => ['name' => 'API'], 'metrics' => ['errors_500' => ['count' => count($last), 'last' => $last]]]]);
    }

    /** @return array<string, array<string, mixed>> */
    private function clients(): array
    {
        return ['acme' => ['name' => 'Acme']];
    }

    private function reporter(PaperclipClient $paperclip): Errors500Reporter
    {
        $incidents = $this->createStub(IncidentReporter::class);
        $incidents->method('settings')->willReturn(self::SETTINGS);

        return new Errors500Reporter($incidents, $paperclip, $this->states, $this->files);
    }
}
