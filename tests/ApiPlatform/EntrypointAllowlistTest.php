<?php

use App\Kernel;
use PHPUnit\Framework\TestCase;

/** api-monitor#20: the API Platform entrypoint only lists the allowlisted resources. */
final class EntrypointAllowlistTest extends TestCase
{
    public function testEntrypointResourcesAreWithinTheAllowlist(): void
    {
        $kernel = new Kernel('test', false);
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $allowlist = $container->getParameter('app.api_resource_allowlist');
            $resources = [];
            foreach ($container->get('api_platform.metadata.resource.name_collection_factory')->create() as $class) {
                if (!str_starts_with($class, 'ApiPlatform\\')) {
                    $resources[] = $class;
                }
            }
        } finally {
            $kernel->shutdown();
        }

        self::assertSame([], array_values(array_diff($resources, $allowlist)), 'Resource outside the allowlist in the entrypoint');
        self::assertLessThanOrEqual(20, count($resources));
        self::assertContains('ControleOnline\Entity\User', $resources);
        self::assertContains('ControleOnline\Entity\People', $resources);
    }
}
