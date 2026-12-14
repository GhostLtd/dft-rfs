<?php

namespace App\Tests\MySQL;

use App\Entity\AuditLog\AuditLog;
use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\Embeddable\LongAddress;
use App\Entity\SurveyStateInterface;
use App\Tests\DataFixtures\Domestic\SurveyFixtures as DomesticSurveyFixtures;
use App\Tests\Support\DatabaseActivityRecorder;
use App\Utility\AuditEntityLogger\SurveyQaLogger;
use App\Utility\Cleanup\SurveyDeleteUtility;
use Doctrine\Common\DataFixtures\ReferenceRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The survey cleanup doesn't hold up writes while it runs: on MySQL, with the migrated schema, through the cleanup's
 * real entry points (a test that set the isolation level itself would pass even if the cleanup didn't).
 */
class CleanupLockingTest extends KernelTestCase
{
    use RunsOnMySql;

    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private SurveyDeleteUtility $deleteUtility;

    #[\Override]
    protected function setUp(): void
    {
        static::bootKernel();
        $container = static::getContainer();
        $connection = $container->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $deleteUtility = $container->get(SurveyDeleteUtility::class);
        $this->assertInstanceOf(SurveyDeleteUtility::class, $deleteUtility);
        $this->deleteUtility = $deleteUtility;
    }

    #[\Override]
    protected function tearDown(): void
    {
        DatabaseActivityRecorder::beforeNextCommit(null);
        DatabaseActivityRecorder::stop();
        parent::tearDown();
    }

    public function testTheAuditLogIsIndexedByEntity(): void
    {
        $this->assertSame(['entity_class', 'entity_id'], $this->connection->fetchFirstColumn(
            "SELECT column_name FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'audit_log' AND index_name = 'IDX_audit_log_entity'
             ORDER BY seq_in_index"
        ));
    }

    public function testTheCleanupsAuditDeleteUsesTheIndexAtCatchUpSize(): void
    {
        $this->loadFixtures([]);
        // A table of some size, as the optimiser's choice depends on it: 50,000 entries over 25,000 surveys
        $this->connection->executeStatement('SET SESSION cte_max_recursion_depth = 100000');
        $this->connection->executeStatement(<<<SQL
            INSERT INTO audit_log (id, category, username, entity_id, entity_class, timestamp, data)
            WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 50000)
            SELECT UUID(), 'survey-qa', '-', LPAD(i DIV 2, 36, '0'), 'App\\\\Entity\\\\Domestic\\\\Survey', NOW(), '[]' FROM n
            SQL);
        $this->connection->fetchAllAssociative('ANALYZE TABLE audit_log');

        // A catch-up's batch is ~8,000 surveys: in one IN list, MySQL scans the whole table instead of using the index
        // (possible_keys: null), so SurveyDeleteUtility::deleteAuditLogEntriesFor() deletes them in chunks
        $catchUp = array_map(fn(int $i) => str_pad((string) $i, 36, '0', STR_PAD_LEFT), range(1000, 8999));
        $this->assertSame('ALL', $this->explainAuditDelete($catchUp)['type'] ?? null, 'The whole batch at once now uses the index: are chunks still needed?');

        $plan = $this->explainAuditDelete(array_slice($catchUp, 0, SurveyDeleteUtility::AUDIT_LOG_DELETE_CHUNK_SIZE));
        $this->assertSame('IDX_audit_log_entity', $plan['key'] ?? null, 'A chunk scans the table: ' . json_encode($plan));

        // …and the cleanup's real delete does send them in chunks that size, and deletes them all (two entries each)
        DatabaseActivityRecorder::start();
        $this->deleteUtility->deleteAuditLogEntriesFor(DomesticSurvey::class, $catchUp);
        DatabaseActivityRecorder::stop();
        $deletes = array_values(array_filter(DatabaseActivityRecorder::getQueries(), fn(string $sql) => str_starts_with(ltrim($sql), 'DELETE FROM audit_log')));
        $this->assertCount(16, $deletes);
        foreach ($deletes as $delete) {
            $this->assertLessThanOrEqual(SurveyDeleteUtility::AUDIT_LOG_DELETE_CHUNK_SIZE + 1, substr_count($delete, '?'));
        }
        $this->assertSame(50000 - 16000, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log'));

        $plan = $this->connection->fetchAssociative(
            'EXPLAIN SELECT * FROM audit_log WHERE entity_class = ? AND entity_id = ?', [DomesticSurvey::class, $catchUp[0]]);
        $this->assertSame('IDX_audit_log_entity', $plan['key'] ?? null);
    }

    public function testWritesGetThroughWhileABatchHoldsItsLocksAndASaveThatRacesItIsSweptLater(): void
    {
        $fixtures = $this->loadFixtures([DomesticSurveyFixtures::class]);
        // Both due for deletion (periods ended in 2021): one with audit entries, one without
        $withEntries = $fixtures->getReference('survey:simple', DomesticSurvey::class);
        $withoutEntries = (new DomesticSurvey())
            ->setSurveyPeriodStart(new \DateTimeImmutable('2021-05-01'))->setSurveyPeriodEnd(new \DateTimeImmutable('2021-05-07'))
            ->setIsNorthernIreland(false)->setRegistrationMark('AB01ABC')
            ->setInvitationAddress((new LongAddress())->setLine1('Whatever'))->setState(SurveyStateInterface::STATE_CLOSED);
        $this->entityManager->persist($withoutEntries);
        $this->entityManager->flush();
        $this->connection->executeStatement('DELETE FROM audit_log');
        $this->auditEntry($withEntries->getId());
        $this->auditEntry($withEntries->getId());
        [$withEntriesId, $withoutEntriesId] = [$withEntries->getId(), $withoutEntries->getId()];
        $this->entityManager->clear();

        $inserts = [];
        $qaSave = null;
        DatabaseActivityRecorder::beforeNextCommit(function () use ($withEntriesId, $withoutEntriesId, &$inserts, &$qaSave) {
            // While the domestic batch, which deletes both surveys and the first's audit entries, holds its locks
            $other = DriverManager::getConnection($this->connection->getParams());
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 2');
            foreach ([
                'far from the deleted surveys' => 'zzzzzzzz-0000-0000-0000-000000000000',
                'next to a survey being deleted' => $withEntriesId . '0',
                'next to a survey in the batch with no entries' => $withoutEntriesId . '0',
            ] as $position => $entityId) {
                try {
                    $other->executeStatement(
                        "INSERT INTO audit_log (id, category, username, entity_id, entity_class, timestamp, data) VALUES (UUID(), 'survey-qa', '-', ?, ?, NOW(), '[]')",
                        [$entityId, DomesticSurvey::class],
                    );
                    $inserts[$position] = 'ok';
                } catch (\Throwable $e) {
                    $inserts[$position] = $e->getMessage();
                }
            }
            $other->close();

            // A real QA save to the survey being deleted, as another request would make it, through AuditLogger
            $qaSave = $this->qaSaveInAnotherProcess($withEntriesId);
        });

        $this->deleteUtility->setCurrentDateForTesting(new \DateTimeImmutable())->deleteOldSurveys();

        $this->assertSame(array_fill_keys(array_keys($inserts), 'ok'), $inserts, 'Inserts held up by the batch');

        // The QA save's own update was held up by the batch's lock on the survey, but AuditLogger had already committed
        // its audit entry (through its own entity manager, in onFlush): left behind, as Codex reproduced
        $this->assertStringContainsString('Lock wait timeout', (string) $qaSave);
        $orphanTimestamp = $this->connection->fetchOne(
            'SELECT timestamp FROM audit_log WHERE entity_id = ? AND category = ?', [$withEntriesId, SurveyQaLogger::CATEGORY]);
        $this->assertNotFalse($orphanTimestamp, 'The racing save left no audit entry: has the race gone, or the test stopped reproducing it?');
        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND category <> ?', [$withEntriesId, SurveyQaLogger::CATEGORY]));

        // Which the sweep removes, once it's more than 48 hours old
        $this->deleteUtility->setCurrentDateForTesting((new \DateTimeImmutable((string) $orphanTimestamp))->modify('+49 hours'))->sweepLeftovers();
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE entity_id = ?', [$withEntriesId]));
    }

    public function testEachSweepStatementRunsAtReadCommittedOnTheCleanupsConnection(): void
    {
        $this->loadFixtures([]);

        DatabaseActivityRecorder::start();
        $this->deleteUtility->sweepLeftovers();
        DatabaseActivityRecorder::stop();

        $queries = DatabaseActivityRecorder::getQueries();
        $deletes = array_keys(array_filter($queries, fn(string $sql) => str_starts_with(ltrim($sql), 'DELETE FROM')));
        $this->assertCount(6, $deletes, 'Notify responses, companies, and audit entries for each of the four survey types');
        foreach ($deletes as $i) {
            $this->assertSame('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $queries[$i - 1] ?? null, $queries[$i]);
        }

        // For the next transaction only: the session itself is unchanged
        $this->assertSame('REPEATABLE-READ', $this->connection->fetchOne('SELECT @@transaction_isolation'));
    }

    public function testAtReadCommittedInsertsGetThroughWhileASweepDeletes(): void
    {
        $this->loadFixtures([]);
        // As LeftoverSweeper::deleteUnlinkedNotifyApiResponses() runs it: READ COMMITTED for the next transaction, then
        // the statement, here held open in a transaction to try writes alongside it
        $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement(
                "DELETE FROM notify_api_response WHERE timestamp < NOW() - INTERVAL 1 DAY
                 AND NOT EXISTS (SELECT 1 FROM domestic_survey_notification_notify_api_responses j WHERE j.notify_api_response_id = notify_api_response.id)"
            );

            $other = DriverManager::getConnection($this->connection->getParams());
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 2');
            $other->executeStatement(
                "INSERT INTO notify_api_response (id, event_name, message_class, endpoint, data, timestamp) VALUES (UUID(), 'invite', 'x', '/v2/notifications/email', '[]', NOW())");
            $other->close();
        } finally {
            $this->connection->rollBack();
        }

        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notify_api_response'));
    }

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    private function explainAuditDelete(array $ids): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $plan = $this->connection->fetchAssociative(
            "EXPLAIN DELETE FROM audit_log WHERE entity_class = ? AND entity_id IN ({$placeholders})",
            [DomesticSurvey::class, ...$ids],
        );
        $this->assertIsArray($plan);

        return $plan;
    }

    private function auditEntry(string $entityId): void
    {
        $this->entityManager->persist((new AuditLog())
            ->setCategory('survey-state')->setUsername('-')->setEntityClass(DomesticSurvey::class)
            ->setEntityId($entityId)->setTimestamp(new \DateTimeImmutable('-1 year'))->setData([]));
        $this->entityManager->flush();
    }

    /**
     * @param list<class-string> $fixtures
     */
    private function loadFixtures(array $fixtures): ReferenceRepository
    {
        $tools = static::getContainer()->get(DatabaseToolCollection::class);
        $this->assertInstanceOf(DatabaseToolCollection::class, $tools);

        return $tools->get()->loadFixtures($fixtures)->getReferenceRepository();
    }

    /**
     * @return string What the save reported: it's expected to time out on the survey's update
     */
    private function qaSaveInAnotherProcess(string $surveyId): string
    {
        // In this process's time zone, so the timestamp it writes reads back as it was meant
        $process = proc_open([PHP_BINARY, '-d', 'date.timezone=' . date_default_timezone_get(), '-r', <<<'PHP'
            use App\Entity\Domestic\Survey;
            use App\Kernel;
            use Symfony\Component\Dotenv\Dotenv;

            require getenv('PROJECT_DIR') . '/vendor/autoload.php';
            (new Dotenv())->bootEnv(getenv('PROJECT_DIR') . '/.env');
            $kernel = new Kernel('test', false);
            $kernel->boot();
            $entityManager = $kernel->getContainer()->get('doctrine')->getManager();
            $entityManager->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 2');
            try {
                $survey = $entityManager->find(Survey::class, getenv('SURVEY_ID'));
                $survey->setQualityAssured(true);
                $entityManager->flush();
                echo 'saved';
            } catch (Throwable $e) {
                echo $e->getMessage();
            }
            PHP], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
                'PROJECT_DIR' => dirname(__DIR__, 2),
                'SURVEY_ID' => $surveyId,
                'APP_ENV' => 'test',
                'DATABASE_URL' => (string) getenv('DATABASE_URL'),
            ]);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        return (string) $output;
    }
}
