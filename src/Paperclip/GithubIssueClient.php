<?php

namespace App\Paperclip;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Channel independent of the orchestrator (api-monitor#13): when the failing service is Paperclip itself, or Paperclip
 * refuses/does not answer, the incident is escalated as a GitHub issue (label agent:sysadmin) through the REST API.
 * Off unless MONITOR_GITHUB_ISSUES_REPO ("owner/repo") and MONITOR_GITHUB_ISSUES_TOKEN are both set.
 * MONITOR_ORCHESTRATOR_SERVICES lists the services ("client/id", comma separated) that are the orchestrator; a
 * service whose monitor type is "orchestrator" counts too.
 */
class GithubIssueClient
{
    public const LABEL = 'agent:sysadmin';
    public const TYPE = 'orchestrator';
    private const API = 'https://api.github.com';

    private readonly Client $http;

    public function __construct(
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
        #[Autowire(env: 'MONITOR_GITHUB_ISSUES_REPO')]
        private readonly string $repo = '',
        #[Autowire(env: 'MONITOR_GITHUB_ISSUES_TOKEN')]
        private readonly string $token = '',
        #[Autowire(env: 'MONITOR_ORCHESTRATOR_SERVICES')]
        private readonly string $orchestrators = '',
    ) {
        $this->http = new Client(['handler' => \GuzzleHttp\HandlerStack::create($handler), 'http_errors' => true]);
    }

    public function enabled(): bool
    {
        return '' !== $this->token && 1 === preg_match('~^[\w.-]+/[\w.-]+$~', $this->repo);
    }

    /** @param array<string, mixed> $target the "target" of the service state (may carry the monitor type) */
    public function isOrchestrator(string $key, array $target): bool
    {
        $keys = array_filter(array_map('trim', explode(',', $this->orchestrators)));

        return in_array($key, $keys, true) || self::TYPE === ($target['type'] ?? null);
    }

    /** @return int issue number */
    public function createIssue(string $title, string $body): int
    {
        $issue = $this->send('/repos/' . $this->repo . '/issues', ['title' => $title, 'body' => $body, 'labels' => [self::LABEL]]);
        if (!isset($issue['number'])) {
            throw new GithubIssueException('Resposta do GitHub sem número da issue.');
        }

        return (int) $issue['number'];
    }

    public function comment(int $number, string $body): void
    {
        $this->send('/repos/' . $this->repo . '/issues/' . $number . '/comments', ['body' => $body]);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     */
    private function send(string $path, array $json): array
    {
        try {
            $response = $this->http->request('POST', self::API . $path, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                    'User-Agent' => 'controleonline-monitor',
                ],
                'json' => $json,
                'timeout' => 8,
                'connect_timeout' => 3,
            ]);
        } catch (RequestException $e) {
            $status = $e->getResponse()?->getStatusCode();
            throw new GithubIssueException(null === $status ? 'Sem conexão com o GitHub.' : 'GitHub respondeu HTTP ' . $status . '.', $status, $e);
        } catch (\Throwable $e) {
            throw new GithubIssueException('Falha ao falar com o GitHub.', null, $e);
        }
        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : [];
    }
}
