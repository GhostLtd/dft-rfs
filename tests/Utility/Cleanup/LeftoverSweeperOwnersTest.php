<?php

namespace App\Tests\Utility\Cleanup;

use App\Entity\NotifyApiResponse;
use App\Utility\Cleanup\LeftoverSweeper;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Early warning: the sweep's owners of Notify API responses are every join table Doctrine maps to them. The
 * authoritative check is against the migrated schema's foreign keys (tests/MySQL/CleanupLeftoversTest).
 */
class LeftoverSweeperOwnersTest extends KernelTestCase
{
    public function testTheSweepCoversEveryMappedOwnerOfNotifyApiResponses(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $joinTables = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationMappings() as $association) {
                // The owning side holds the join table: these are all unidirectional, so it's every one
                if ($association instanceof ManyToManyOwningSideMapping && $association->targetEntity === NotifyApiResponse::class) {
                    $joinTables[] = $association->joinTable->name;
                }
            }
        }

        $this->assertEqualsCanonicalizing(LeftoverSweeper::NOTIFY_API_RESPONSE_OWNERS, $joinTables);
    }

    public function testTheAuditSweepsTablesAreTheSurveyTypesTables(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        foreach (LeftoverSweeper::AUDITED_SURVEY_TABLES as $class => $table) {
            $this->assertSame($table, $entityManager->getClassMetadata($class)->getTableName(), $class);
        }
    }
}
