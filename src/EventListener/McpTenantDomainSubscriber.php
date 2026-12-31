<?php

namespace App\EventListener;

use ControleOnline\Service\DomainService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Selects the tenant from the MCP URL before multi-tenancy switches databases. */
final class McpTenantDomainSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly DomainService $domainService)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // DatabaseSwitchListener runs at priority 512, before routing at 32.
        return [KernelEvents::REQUEST => ['applyTenantDomain', 600]];
    }

    public function applyTenantDomain(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        // Exact /mcp or /mcp/{tenant.domain} only.
        if (preg_match('#^/mcp/?$#', $path) === 1) {
            $tenantDomain = '';
        } elseif (preg_match('#^/mcp/((?=.*\.)[A-Za-z0-9.-]+)/?$#', $path, $matches) === 1) {
            $tenantDomain = $matches[1];
        } else {
            return;
        }

        $domain = trim($tenantDomain) !== '' ? trim($tenantDomain) : $this->domainService->getMainDomain();
        if ($domain === '') {
            return;
        }

        // The MCP URL is authoritative; ignore client-provided tenant headers.
        $request->headers->set('app-domain', $domain);
        $request->attributes->set('app-domain', $domain);
    }
}
