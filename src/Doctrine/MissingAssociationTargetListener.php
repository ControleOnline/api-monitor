<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;

/**
 * The monitor installs only part of the controleonline packages (api-monitor#10). Entities of the kept packages
 * still map associations to entities of packages that are not installed (People#productPeople -> products,
 * Document#vehicle -> logistic, Task#order -> orders). Doctrine refuses a mapping whose target class does not
 * exist, so those associations are dropped before validation: the properties stay on the objects, unmapped
 * (their columns are left untouched).
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class MissingAssociationTargetListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();

        foreach ($metadata->associationMappings as $field => $mapping) {
            if (!class_exists($mapping->targetEntity) && !interface_exists($mapping->targetEntity)) {
                unset($metadata->associationMappings[$field]);
            }
        }
    }
}
