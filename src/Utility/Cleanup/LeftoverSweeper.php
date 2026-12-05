<?php

namespace App\Utility\Cleanup;

use Doctrine\DBAL\Connection;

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
        return (int) $this->connection->executeStatement(
            'DELETE FROM international_company WHERE NOT EXISTS (SELECT 1 FROM international_survey s WHERE s.company_id = international_company.id)',
        );
    }
}
