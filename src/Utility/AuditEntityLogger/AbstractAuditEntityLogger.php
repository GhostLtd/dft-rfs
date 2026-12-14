<?php

namespace App\Utility\AuditEntityLogger;

use App\Entity\AuditLog\AuditLog;
use DateTimeImmutable;
use Ghost\GovUkCoreBundle\Utility\EntityClass;

abstract class AbstractAuditEntityLogger implements AuditEntityLogger
{
    abstract function getCategory(): string;

    protected function getEntityId($entity): string
    {
        return (string) $entity->getId();
    }

    protected function createLog(string $username, object $entity, array $data): AuditLog
    {
        return (new AuditLog())
            ->setCategory($this->getCategory())
            ->setUsername($username)
            ->setEntityId($this->getEntityId($entity))
            ->setEntityClass(EntityClass::of($entity))
            ->setTimestamp(new DateTimeImmutable())
            ->setData($data);
    }

    protected function implementsInterface(string $className, string $interfaceName): bool
    {
        $interfaces = class_implements($className);
        return $interfaces && in_array($interfaceName, $interfaces);
    }
}