<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Entrypoint allowlist (api-monitor#20). The kept controleonline packages ship many more API resources than the
 * monitor panel, login and /mcp use. Only the classes listed in the app.api_resource_allowlist parameter
 * (config/packages/api_resource_allowlist.yaml) are exposed; entities and tables are untouched.
 * Classes of the API Platform itself (errors, violations) are always kept.
 */
#[AsDecorator('api_platform.metadata.resource.name_collection_factory.cached')]
final class AllowlistResourceNameCollectionFactory implements ResourceNameCollectionFactoryInterface
{
    /** @param list<class-string> $allowlist */
    public function __construct(
        #[AutowireDecorated]
        private readonly ResourceNameCollectionFactoryInterface $inner,
        #[Autowire('%app.api_resource_allowlist%')]
        private readonly array $allowlist,
    ) {
    }

    public function create(): ResourceNameCollection
    {
        $kept = [];
        foreach ($this->inner->create() as $class) {
            if (str_starts_with($class, 'ApiPlatform\\') || \in_array($class, $this->allowlist, true)) {
                $kept[] = $class;
            }
        }

        return new ResourceNameCollection($kept);
    }
}
