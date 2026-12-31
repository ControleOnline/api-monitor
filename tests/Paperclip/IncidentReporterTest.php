<?php

namespace App\Tests\Paperclip;

use App\Entity\PaperclipSettings;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\IncidentReporter;
use App\Paperclip\PaperclipClient;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** IncidentReporter follows the real state of the Paperclip issue (monitor-service#58). */
final class IncidentReporterTest extends TestCase
{
    private string $dir;
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/incident-reporter-' . bin2hex(random_bytes(4));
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

    public function testOpenIssueKeepsSilence(): void
    {
        $reporter = $this->reporter([$this->issue('in_progress')], $this->incident());
        $out = $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);

        self::assertSame(['GET /api/issues/iss-1'], $this->calls());
        self::assertSame(0, $out['paperclip']['commented']);
        self::assertSame('in_progress', $reporter->incidents()['acme/site']['issue_status']);
    }

    public function testLookupIsThrottledToOncePerInterval(): void
    {
        $reporter = $this->reporter([$this->issue('todo')], $this->incident());
        $reporter([], [], microtime(true) + 60);
        $reporter([], [], microtime(true) + 60); // second round: no new request

        self::assertCount(1, $this->calls());
    }

    public function testClosedIssueWithServiceStillDownGetsOneComment(): void
    {
        $reporter = $this->reporter([$this->issue('done'), new Response(201, [], '{}'), $this->issue('done')], $this->incident());
        $out = $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);

        self::assertSame(['GET /api/issues/iss-1', 'POST /api/issues/iss-1/comments'], $this->calls());
        self::assertSame(1, $out['paperclip']['commented']);
        $body = json_decode((string) $this->history[1]['request']->getBody(), true);
        self::assertStringContainsString('continua fora do ar', $body['body']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $body['clientRequestId']);

        // Next lookup (interval elapsed) still sees it closed: not commented twice.
        $this->age($reporter);
        $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);
        self::assertCount(3, $this->calls());
    }

    public function testReopenedIssueIsSilentAndAllowsANewCommentAfterNextClosure(): void
    {
        $reporter = $this->reporter([$this->issue('done'), new Response(201, [], '{}'), $this->issue('todo'), $this->issue('cancelled'), new Response(201, [], '{}')], $this->incident());
        $reporter([], [], microtime(true) + 60);
        $this->age($reporter);
        $reporter([], [], microtime(true) + 60); // reopened: silence
        $this->age($reporter);
        $reporter([], [], microtime(true) + 60); // closed again: comment again

        self::assertSame(2, count(array_filter($this->calls(), static fn ($c) => str_starts_with($c, 'POST'))));
    }

    public function testLookupFailureKeepsSilence(): void
    {
        $reporter = $this->reporter([new Response(500)], $this->incident());
        $out = $reporter([], [], microtime(true) + 60);

        self::assertSame(['GET /api/issues/iss-1'], $this->calls());
        self::assertSame(0, $out['paperclip']['commented']);
        $incident = $reporter->incidents()['acme/site'];
        self::assertNotNull($incident['last_lookup_error']);
        self::assertSame(0, $incident['attempts']);
    }

    public function testClosedIssueThatRefusesCommentsOpensANewOneLinkedToTheOld(): void
    {
        $reporter = $this->reporter([$this->issue('done'), new Response(422), new Response(201, [], json_encode(['id' => 'iss-2', 'identifier' => 'FTC-2']))], $this->incident());
        $out = $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);

        $incident = $reporter->incidents()['acme/site'];
        self::assertSame(1, $out['paperclip']['created']);
        self::assertSame('iss-2', $incident['issue_id']);
        self::assertSame('FTC-1', $incident['previous_issue']);
    }

    public function testRecoveryStillCommentsOnTheCurrentIssueWithoutLookup(): void
    {
        $reporter = $this->reporter([new Response(201, [], '{}'), new Response(200, [], '{}')], $this->incident(), 'up');
        $out = $reporter([], [], microtime(true) + 60);

        self::assertSame(['POST /api/issues/iss-1/comments', 'PATCH /api/issues/iss-1'], $this->calls());
        self::assertSame(1, $out['paperclip']['closed']);
        self::assertSame(1, $out['paperclip']['commented']);
        self::assertSame([], $reporter->incidents());
    }

    public function testRecoveryDeliversTheFullReportWithTheOutageEvidence(): void
    {
        $incident = $this->incident();
        $incident['opened_at'] = time() - 3600;
        $reporter = $this->reporter([new Response(201, [], '{}'), new Response(200, [], '{}')], $incident, 'up');
        $this->history([
            ['at' => time() - 60, 'ok' => true, 'response_ms' => 120],
            ['at' => time() - 120, 'ok' => false, 'error' => 'HTTP 502', 'http_status' => 502],
            ['at' => time() - 1800, 'ok' => false, 'error' => 'connection timeout'],
        ]);
        $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);

        $body = json_decode((string) $this->history[0]['request']->getBody(), true)['body'];
        self::assertStringContainsString('Relatório pós-recuperação', $body);
        self::assertStringContainsString('Checks no período:** 3, dos quais 2 falharam', $body);
        self::assertStringContainsString('HTTP 502 ×1', $body);
        self::assertStringContainsString('Timeouts:** 1', $body);
        self::assertStringContainsString('Paperclip · issue FTC-1', $body);
        self::assertStringContainsString('Site (Acme)', $body);
    }

    public function testIncidentIsNotClosedUntilTheReportIsDelivered(): void
    {
        $reporter = $this->reporter([new Response(503), new Response(201, [], '{}'), new Response(200, [], '{}')], $this->incident(), 'up');
        $out = $reporter([], [], microtime(true) + 60);

        self::assertSame(1, $out['paperclip']['failed']);
        self::assertArrayHasKey('acme/site', $reporter->incidents()); // report owed: incident stays open

        $out = $reporter([], [], microtime(true) + 60);
        self::assertSame(1, $out['paperclip']['commented']);
        self::assertSame([], $reporter->incidents());
        $body = json_decode((string) $this->history[1]['request']->getBody(), true)['body'];
        self::assertStringContainsString('Falhas de envio do aviso:** 1 tentativa(s) falha(s)', $body);
    }

    public function testEscalationOnceAfterDeadlineAndRecoveryCloses(): void
    {
        $incident = $this->incident();
        $incident['opened_at'] = time() - 7200;
        $reporter = $this->reporter([
            new Response(201, [], '{}'), // escalation comment
            new Response(201, [], '{}'), // recovery report
            new Response(200, [], '{}'), // close PATCH
        ], $incident);
        $out = $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);
        self::assertSame(1, $out['paperclip']['escalated']);
        self::assertSame(['POST /api/issues/iss-1/comments'], $this->calls());
        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        self::assertStringContainsString('Escalação do C3PO', $body['body']);

        // Still DOWN next round: no second escalation (no spam), issue lookup only.
        $out = $reporter([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);
        self::assertSame(0, $out['paperclip']['escalated']);
        self::assertCount(1, array_filter($this->calls(), static fn ($c) => str_starts_with($c, 'POST')));
    }

    /** @param list<array<string, mixed>> $entries service history, newest first */
    private function history(array $entries): void
    {
        $files = new JsonFileStore($this->dir);
        $state = $files->read('state', 'acme');
        $state['site']['history'] = $entries;
        $files->write('state', 'acme', $state);
    }

    private function issue(string $status): Response
    {
        return new Response(200, [], json_encode(['id' => 'iss-1', 'status' => $status]));
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_map(static fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $this->history);
    }

    /** Pretends the last lookup was long ago. */
    private function age(IncidentReporter $reporter): void
    {
        $files = new JsonFileStore($this->dir);
        $all = $files->read('paperclip', 'incidents');
        foreach ($all as &$i) {
            $i['issue_status_checked_at'] = 1;
        }
        $files->write('paperclip', 'incidents', $all);
    }

    /** @param list<Response> $responses */
    private function reporter(array $responses, array $incident, string $status = 'down'): IncidentReporter
    {
        $mock = new MockHandler($responses);
        $stack = \GuzzleHttp\HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $client = new PaperclipClient($stack);

        $box = new SecretBox(SecretBox::generateKey());
        $settings = (new PaperclipSettings())->setBaseUrl('https://paperclip.test')->setApiKeyEncrypted($box->encrypt('k'))->setCompany('c1', 'C')->setAgent('a1', 'A')->setEnabled(true);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($settings);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $files = new JsonFileStore($this->dir);
        $files->write('paperclip', 'incidents', ['acme/site' => $incident]);
        $files->write('state', 'acme', ['site' => ['status' => $status, 'target' => ['name' => 'Site', 'url' => 'https://acme.test/', 'min_interval' => 60], 'last_result' => ['error' => 'HTTP 502'], 'history' => [], 'alerts' => []]]);

        return new IncidentReporter($em, $client, $box, new StateStore($files), $files);
    }

    private function incident(): array
    {
        return ['client' => 'acme', 'id' => 'site', 'opened_at' => time() - 600, 'issue_id' => 'iss-1', 'issue_identifier' => 'FTC-1', 'recovered_at' => null, 'attempts' => 0, 'last_error' => null];
    }
}
