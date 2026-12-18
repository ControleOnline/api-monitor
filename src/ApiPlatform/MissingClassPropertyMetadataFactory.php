<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * The monitor installs only part of the controleonline packages (api-monitor#10). Some properties of the kept
 * resources are typed with classes of packages that are not installed (Document#vehicle -> logistic, ...).
 * API Platform cannot describe or serialize a type whose class does not exist, so those properties are left out
 * of the API (not readable, not writable). App\Doctrine\MissingAssociationTargetListener drops their mapping.
 */
#[AsDecorator('api_platform.metadata.property.metadata_factory')]
final class MissingClassPropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    public function __construct(
        #[AutowireDecorated]
        private readonly PropertyMetadataFactoryInterface $inner,
    ) {
    }

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $metadata = $this->inner->create($resourceClass, $property, $options);

        if (!self::referencesMissingClass($metadata)) {
            return $metadata;
        }

        return $metadata->withNativeType(null)->withReadable(false)->withWritable(false);
    }

    private static function referencesMissingClass(ApiProperty $metadata): bool
    {
        $classes = [];
        if (null !== $nativeType = $metadata->getNativeType()) {
            // Class names of the type, including collection values and union members.
            preg_match_all('/[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)+/', (string) $nativeType, $matches);
            $classes = $matches[0];
        }

        foreach ($classes as $class) {
            if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
                return true;
            }
        }

        return false;
    }
}
