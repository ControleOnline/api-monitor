<?php

namespace App\Tests\Paperclip;

use App\Entity\PaperclipSettings;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Paperclip\FlapTracker;
use App\Paperclip\IncidentReporter;
use App\Paperclip\PaperclipClient;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Short incidents are registered and an oscillation is grouped into one "unstable" incident (api-monitor#13). */
final class FlapGroupingTest extends TestCase
{
    private string $dir;
    private JsonFileStore $files;
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flap-' . bin2hex(random_bytes(4));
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

    public function testTrackerCountsDropsInTheWindowAndGroupsTheNext(): void
    {
        $t = new FlapTracker($this->files, 3, 1800);

        self::assertSame('normal', $t->drop('a/s', 1000)['state']);
        self::assertSame('normal', $t->drop('a/s', 1200)['state']);
        self::assertSame(['count' => 3, 'state' => 'unstable'], $t->drop('a/s', 1400));
        self::assertSame('grouped', $t->drop('a/s', 1600)['state']);
        self::assertSame('grouped', $t->drop('a/s', 3300)['state'], 'each drop renews the oscillation');
        self::assertSame('normal', $t->drop('a/s', 3300 + 1801)['state'], 'quiet for a whole window: a new drop is a normal incident');
        self::assertSame('normal', $t->drop('b/s', 1000)['state'], 'other services are independent');
    }

    public function testTrackerOffWithThresholdZero(): void
    {
        $t = new FlapTracker($this->files, 0, 1800);
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame('normal', $t->drop('a/s', 1000 + $i)['state']);
        }
    }

    public function testShortIncidentIsRegisteredAfterRecoveryWithTheDuration(): void
    {
        // Paperclip refuses the notice (503); the service is back before it gets through: the incident is not dropped.
        $r = $this->reporter([new Response(503), new Response(201, [], '{"id":"i1","identifier":"FTC-1"}'), new Response(201, [], '{}')]);

        $r($this->down(), [], microtime(true) + 60);
        $this->setStatus('up');
        $r($this->up(), [], microtime(true) + 60);
        $r([], [], microtime(true) + 60);

        self::assertSame(['POST /api/companies/c1/issues', 'POST /api/companies/c1/issues', 'POST /api/issues/i1/comments'], $this->calls());
        self::assertStringContainsString('normalizou', (string) $this->history[2]['request']->getBody());
        self::assertSame([], $r->incidents());
    }

    public function testOscillationBecomesOneUnstableIncidentAndTheRestIsGrouped(): void
    {
        $ok = static fn (string $n) => new Response(201, [], '{"id":"i' . $n . '","identifier":"FTC-' . $n . '"}');
        $done = static fn () => new Response(200, [], '{}');
        $r = $this->reporter([$ok('1'), $done(), $done(), $ok('2'), $done(), $done(), $ok('3'), $done(), $done()], new FlapTracker($this->files, 3, 1800));

        for ($drop = 1; $drop <= 6; ++$drop) {
            $this->setStatus('down');
            $r($this->down(), [], microtime(true) + 60);
            $this->setStatus('up');
            $r($this->up(), [], microtime(true) + 60);
        }

        // 2 normal incidents + 1 unstable (issue, recovery comment and close each); drops 4, 5 and 6 are grouped: no calls.
        self::assertCount(9, $this->calls());
        $titles = array_values(array_filter(array_map(static fn ($h) => json_decode((string) $h['request']->getBody(), true)['title'] ?? null, $this->history)));
        self::assertStringContainsString('Fora do ar', $titles[0]);
        self::assertStringContainsString('Instável', $titles[2]);
        self::assertStringContainsString('3 quedas em 30 min', $titles[2]);
        self::assertSame([], $r->incidents());
    }

    public function testGroupedDropThatLastsGetsItsOwnIssue(): void
    {
        $ok = new Response(201, [], '{"id":"i9","identifier":"FTC-9"}');
        $tracker = new FlapTracker($this->files, 1, 1800); // every drop after the first is grouped
        $tracker->drop('acme/site', time() - 100);
        $r = $this->reporter([$ok], $tracker);

        $r($this->down(), [], microtime(true) + 60);
        self::assertCount(0, $this->calls(), 'grouped: silent');

        $all = $this->files->read('paperclip', 'incidents');
        $all['acme/site']['opened_at'] = time() - IncidentReporter::GROUPED_MAX_DOWN - 5;
        $this->files->write('paperclip', 'incidents', $all);
        $r([], [], microtime(true) + 60);

        self::assertCount(1, $this->calls(), 'still down after the limit: it is a real outage');
    }

    public function testOscillationEndsWithAReportCountingTheGroupedDrops(): void
    {
        $ok = new Response(201, [], '{"id":"i1","identifier":"FTC-1"}');
        $tracker = new FlapTracker($this->files, 2, 1800);
        $tracker->drop('acme/site', time() - 100);
        $r = $this->reporter([$ok, new Response(201, [], '{}'), new Response(200, [], '{}'), new Response(201, [], '{}')], $tracker);

        $r($this->down(), [], microtime(true) + 60); // 2nd drop: the unstable incident, with its issue
        $this->setStatus('up');
        $r($this->up(), [], microtime(true) + 60);
        foreach ([1, 2] as $_) { // two more drops: grouped, silent
            $this->setStatus('down');
            $r($this->down(), [], microtime(true) + 60);
            $this->setStatus('up');
            $r($this->up(), [], microtime(true) + 60);
        }
        self::assertCount(3, $this->calls(), 'issue + its own recovery comment and close; the grouped drops stay silent');

        $r([], [], microtime(true) + 60);
        self::assertCount(3, $this->calls(), 'oscillation still on: no report yet');

        $flaps = $this->files->read('paperclip', 'flaps');
        $flaps['acme/site']['unstable_until'] = time() - 1;
        $this->files->write('paperclip', 'flaps', $flaps);
        $r([], [], microtime(true) + 60);
        $r([], [], microtime(true) + 60);

        self::assertCount(4, $this->calls(), 'one report, not repeated');
        $body = json_decode((string) $this->history[3]['request']->getBody(), true)['body'];
        self::assertStringContainsString('Relatório pós-recuperação', $body);
        self::assertStringContainsString('Quedas agrupadas depois da primeira:** 2', $body);
        self::assertSame([], $this->files->read('paperclip', 'flaps'));
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_map(static fn ($h) => $h['request']->getMethod() . ' ' . $h['request']->getUri()->getPath(), $this->history);
    }

    private function down(): array
    {
        return [['client' => 'acme', 'id' => 'site', 'from' => 'up', 'to' => 'down', 'state' => ['since' => time() - 60]]];
    }

    private function up(): array
    {
        return [['client' => 'acme', 'id' => 'site', 'from' => 'down', 'to' => 'up', 'state' => []]];
    }

    private function setStatus(string $status): void
    {
        $all = $this->files->read('state', 'acme');
        $all['site']['status'] = $status;
        $this->files->write('state', 'acme', $all);
    }

    /** @param list<Response> $responses */
    private function reporter(array $responses, ?FlapTracker $flaps = null): IncidentReporter
    {
        $stack = \GuzzleHttp\HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $box = new SecretBox(SecretBox::generateKey());
        $settings = (new PaperclipSettings())->setBaseUrl('https://paperclip.test')->setApiKeyEncrypted($box->encrypt('k'))->setCompany('c1', 'C')->setAgent('a1', 'A')->setEnabled(true);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn($settings);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $this->files->write('state', 'acme', ['site' => ['status' => 'down', 'target' => ['name' => 'Site', 'url' => 'https://acme.test/', 'min_interval' => 60], 'last_result' => ['error' => 'timeout'], 'history' => [], 'alerts' => []]]);

        return new IncidentReporter($em, new PaperclipClient($stack), $box, new StateStore($this->files), $this->files, null, $flaps);
    }
}
