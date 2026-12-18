<?php

namespace App\Tests\Paperclip;

use App\Entity\PaperclipSettings;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\GithubIssueClient;
use App\Paperclip\IncidentReporter;
use App\Paperclip\PaperclipClient;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** GitHub escalation when the orchestrator is down or refuses the notice (api-monitor#13). */
final class GithubEscalationTest extends TestCase
{
    private string $dir;
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gh-escalation-' . bin2hex(random_bytes(4));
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

    public function testOrchestratorDownOpensOneGithubIssueAndNeverTouchesPaperclip(): void
    {
        $r = $this->reporter(['acme/paperclip'], [new Response(201, [], '{"number":77}')], [], 'down', 'paperclip');
        $down = [['client' => 'acme', 'id' => 'paperclip', 'from' => 'up', 'to' => 'down', 'state' => ['since' => time() - 120]]];

        $out = $r($down, ['acme' => ['name' => 'Acme']], microtime(true) + 60);
        $r([], ['acme' => ['name' => 'Acme']], microtime(true) + 60); // next minute: nothing new
        $r([], ['acme' => ['name' => 'Acme']], microtime(true) + 60);

        self::assertSame(1, $out['paperclip']['github']);
        self::assertSame(['POST /repos/acme/ops/issues'], $this->calls());
        $req = $this->history[0]['request'];
        self::assertSame('Bearer ghs_secret', $req->getHeaderLine('Authorization'));
        $body = json_decode((string) $req->getBody(), true);
        self::assertSame(['agent:sysadmin'], $body['labels']);
        self::assertSame(77, $r->incidents()['acme/paperclip']['github_issue']);
    }

    public function testRecoveryCommentsOnTheGithubIssueAndClosesTheIncident(): void
    {
        $r = $this->reporter(['acme/paperclip'], [new Response(201, [], '{"number":77}'), new Response(201, [], '{}')], [], 'down', 'paperclip');
        $down = [['client' => 'acme', 'id' => 'paperclip', 'from' => 'up', 'to' => 'down', 'state' => ['since' => time() - 600]]];
        $r($down, [], microtime(true) + 60);
        $this->setStatus('up');
        $out = $r([['client' => 'acme', 'id' => 'paperclip', 'from' => 'down', 'to' => 'up', 'state' => []]], [], microtime(true) + 60);

        self::assertSame(['POST /repos/acme/ops/issues', 'POST /repos/acme/ops/issues/77/comments'], $this->calls());
        self::assertSame(1, $out['paperclip']['commented']);
        self::assertSame([], $r->incidents());
    }

    public function testOrchestratorIsIdentifiedByMonitorTypeToo(): void
    {
        $r = $this->reporter([], [new Response(201, [], '{"number":5}')], [], 'down', 'orch', 'orchestrator');
        $out = $r([['client' => 'acme', 'id' => 'orch', 'from' => 'up', 'to' => 'down', 'state' => []]], [], microtime(true) + 60);

        self::assertSame(1, $out['paperclip']['github']);
    }

    public function testPaperclipRefusingFallsBackToGithubOnce(): void
    {
        $r = $this->reporter([], [new Response(503), new Response(201, [], '{"number":9}')], [], 'down', 'site');
        $down = [['client' => 'acme', 'id' => 'site', 'from' => 'up', 'to' => 'down', 'state' => []]];
        $out = $r($down, [], microtime(true) + 60);
        $r([], [], microtime(true) + 60);

        self::assertSame(1, $out['paperclip']['failed'] > 0 ? 1 : 0);
        self::assertSame(1, $out['paperclip']['github']);
        self::assertSame(9, $r->incidents()['acme/site']['github_issue']);
        self::assertCount(2, $this->calls());
    }

    public function testDisabledWithoutEnvKeepsPaperclipBehaviour(): void
    {
        $r = $this->reporter(['acme/paperclip'], [new Response(201, [], '{"id":"i1","identifier":"FTC-1"}')], [], 'down', 'paperclip', null, false);
        $out = $r([['client' => 'acme', 'id' => 'paperclip', 'from' => 'up', 'to' => 'down', 'state' => []]], [], microtime(true) + 60);

        self::assertSame(1, $out['paperclip']['created']);
        self::assertSame(['POST /api/companies/c1/issues'], $this->calls());
    }

    public function testGithubFailureIsRetriedOnTheNextRun(): void
    {
        $r = $this->reporter(['acme/paperclip'], [new Response(500), new Response(201, [], '{"number":3}')], [], 'down', 'paperclip');
        $down = [['client' => 'acme', 'id' => 'paperclip', 'from' => 'up', 'to' => 'down', 'state' => []]];
        $first = $r($down, [], microtime(true) + 60);
        $second = $r([], [], microtime(true) + 60);

        self::assertSame(1, $first['paperclip']['failed']);
        self::assertSame(1, $second['paperclip']['github']);
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_map(static fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $this->history);
    }

    private function setStatus(string $status): void
    {
        $files = new JsonFileStore($this->dir);
        $all = $files->read('state', 'acme');
        foreach ($all as &$s) {
            $s['status'] = $status;
        }
        $files->write('state', 'acme', $all);
    }

    /** @param list<string> $orchestrators @param list<Response> $responses */
    private function reporter(array $orchestrators, array $responses, array $unused, string $status, string $id, ?string $type = null, bool $githubOn = true): IncidentReporter
    {
        $mock = new MockHandler($responses);
        $stack = \GuzzleHttp\HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $github = new GithubIssueClient($stack, $githubOn ? 'acme/ops' : '', $githubOn ? 'ghs_secret' : '', implode(',', $orchestrators));
        $box = new SecretBox(SecretBox::generateKey());
        $settings = (new PaperclipSettings())->setBaseUrl('https://paperclip.test')->setApiKeyEncrypted($box->encrypt('k'))->setCompany('c1', 'C')->setAgent('a1', 'A')->setEnabled(true);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($settings);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $files = new JsonFileStore($this->dir);
        $files->write('state', 'acme', [$id => ['status' => $status, 'target' => ['name' => 'Svc', 'url' => 'https://acme.test/', 'min_interval' => 60, 'type' => $type], 'last_result' => ['error' => 'timeout'], 'history' => [], 'alerts' => []]]);

        return new IncidentReporter($em, new PaperclipClient($stack), $box, new StateStore($files), $files, $github);
    }
}
