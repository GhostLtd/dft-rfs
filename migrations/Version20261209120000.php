<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index audit_log (entity_class, entity_id): the survey cleanup deletes and the state queries read by them, and scanned the whole table';
    }

    // DDL commits implicitly on MySQL
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Built online: reads and writes carry on, and LOCK=NONE makes it fail rather than take a stronger lock. It still
        // takes brief metadata locks at its start and end, so it mustn't run during a survey cleanup. (No comma between
        // the options: MySQL 8.0.18 rejects that form.)
        $this->addSql('CREATE INDEX IDX_audit_log_entity ON audit_log (entity_class, entity_id) ALGORITHM=INPLACE LOCK=NONE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_audit_log_entity ON audit_log');
    }
}
