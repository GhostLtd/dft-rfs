<?php

namespace App\Utility\Cleanup;

use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\International\Survey as InternationalSurvey;
use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\RoRo\Survey as RoRoSurvey;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

/**
 * Deletes what only existed for surveys (and RoRo users) that are gone: Notify API responses linked to nothing, and
 * international companies no survey uses. Run at the end of the survey cleanup, after its batches have committed, so it
 * also catches what other deletions (e.g. the admin's) leave.
 *
 * A survey's notifications, and their links to Notify responses, are deleted by the database (ON DELETE CASCADE), so
 * Doctrine never sees which responses that leaves linked to nothing. Deleting a RoRo user does the same to its own.
 */
class LeftoverSweeper
{
    /**
     * Every table that can link a Notify response to its owner. A response linked only through a table missing from
     * here would be deleted, so it's checked against the migrated schema's foreign keys (tests/MySQL) and Doctrine's
     * metadata.
     */
    public const array NOTIFY_API_RESPONSE_OWNERS = [
        'domestic_survey_notification_notify_api_responses',
        'international_survey_notification_notify_api_responses',
        'pre_enquiry_notification_notify_api_responses',
        'roro_user_notify_api_responses',
    ];

    /**
     * The survey types whose audit entries the cleanup deletes, and their tables: an entry of one of these whose survey
     * is gone is left over. Checked against Doctrine's metadata in the tests.
     */
    public const array AUDITED_SURVEY_TABLES = [
        DomesticSurvey::class => 'domestic_survey',
        InternationalSurvey::class => 'international_survey',
        PreEnquiry::class => 'pre_enquiry',
        RoRoSurvey::class => 'roro_survey',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param \DateTimeImmutable $writtenBefore Only responses written before this, a margin for one written ahead of
     *     its link (AlphagovNotifyMessengerSubscriber saves both in one flush)
     * @return int How many were deleted
     */
    public function deleteUnlinkedNotifyApiResponses(\DateTimeImmutable $writtenBefore): int
    {
        $notLinked = implode(' AND ', array_map(
            fn(string $owner) => "NOT EXISTS (SELECT 1 FROM {$owner} j WHERE j.notify_api_response_id = notify_api_response.id)",
            self::NOTIFY_API_RESPONSE_OWNERS,
        ));

        // Single-table DELETE … WHERE NOT EXISTS: runs on MySQL and SQLite alike
        $this->readCommittedForTheNextStatement();
        return (int) $this->connection->executeStatement(
            "DELETE FROM notify_api_response WHERE timestamp < ? AND {$notLinked}",
            [$writtenBefore->format('Y-m-d H:i:s')],
        );
    }

    /**
     * No age margin needed: the import (SampleImporter) and the admin save a company with its survey, in one flush
     *
     * @return int How many were deleted
     */
    public function deleteUnusedInternationalCompanies(): int
    {
        $this->readCommittedForTheNextStatement();
        return (int) $this->connection->executeStatement(
            'DELETE FROM international_company WHERE NOT EXISTS (SELECT 1 FROM international_survey s WHERE s.company_id = international_company.id)',
        );
    }

    /**
     * Audit entries of surveys that are gone. The cleanup deletes a batch's entries with its surveys, but AuditLogger
     * commits a save's entry before the save's own transaction (through its own entity manager, in onFlush), so a save
     * to a survey being deleted can leave one behind: this catches it on a later run.
     *
     * @param \DateTimeImmutable $writtenBefore Only entries written before this: for the same reason, a new survey's
     *     first entries are committed briefly before the survey is
     * @return int How many were deleted
     */
    public function deleteOrphanedAuditLogEntries(\DateTimeImmutable $writtenBefore): int
    {
        $deleted = 0;
        foreach (self::AUDITED_SURVEY_TABLES as $class => $table) {
            $this->readCommittedForTheNextStatement();
            $deleted += (int) $this->connection->executeStatement(
                "DELETE FROM audit_log WHERE entity_class = ? AND timestamp < ?
                 AND NOT EXISTS (SELECT 1 FROM {$table} s WHERE s.id = audit_log.entity_id)",
                [$class, $writtenBefore->format('Y-m-d H:i:s')],
            );
        }

        return $deleted;
    }

    /**
     * On MySQL, each sweep's statement runs at READ COMMITTED: under the default REPEATABLE READ, the rows (and gaps) its
     * scan passes are locked until it ends, holding up writes to the table. Without SESSION, this applies to the next
     * transaction only: the statement, run in autocommit.
     */
    private function readCommittedForTheNextStatement(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }
}
