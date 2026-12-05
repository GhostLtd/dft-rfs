<?php

namespace App\Tests\Utility\Cleanup;

use App\Repository\SurveyDeletionInterface;
use App\Utility\Cleanup\LeftoverSweeper;
use App\Utility\Cleanup\QuarterHelperInterface;
use App\Utility\Cleanup\SurveyDeleteUtility;
use App\Utility\Domestic\DeleteHelper as DomesticDeleteHelper;
use App\Utility\International\DeleteHelper as InternationalDeleteHelper;
use App\Utility\PreEnquiry\DeleteHelper as PreEnquiryDeleteHelper;
use App\Utility\Quarter\QuarterHelperProvider;
use App\Utility\RoRo\DeleteHelper as RoRoDeleteHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A survey type's batch of deletions fails part-way: whatever is thrown (an \Error included), it's rolled back if its
 * transaction is still open, the failure is logged, and the original error is what reaches the caller.
 */
class SurveyDeleteUtilityTransactionTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;
    private Connection&MockObject $connection;
    private QuarterHelperProvider&MockObject $quarterHelperProvider;
    private TestHandler $log;
    private SurveyDeleteUtility $utility;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($this->connection);
        $this->quarterHelperProvider = $this->createMock(QuarterHelperProvider::class);

        $this->log = new TestHandler();
        $this->utility = new SurveyDeleteUtility(
            $this->entityManager,
            new Logger('test', [$this->log]),
            $this->quarterHelperProvider,
            $this->createStub(DomesticDeleteHelper::class),
            $this->createStub(InternationalDeleteHelper::class),
            $this->createStub(PreEnquiryDeleteHelper::class),
            $this->createStub(RoRoDeleteHelper::class),
            $this->createStub(LeftoverSweeper::class),
        );
    }

    public function testAnErrorRollsBackTheOpenTransactionLogsAndIsRethrown(): void
    {
        $failure = $this->failInsideTheBatch();
        $this->connection->method('isTransactionActive')->willReturn(true);
        $this->entityManager->expects($this->once())->method('beginTransaction');
        $this->entityManager->expects($this->once())->method('rollback');
        $this->entityManager->expects($this->never())->method('commit');

        $this->assertRethrows($failure);
        $this->assertTrue($this->log->hasErrorThatContains('Failure whilst trying to delete surveys of type'));
    }

    public function testAFailedCommitThatEndedTheTransactionIsNotRolledBackButIsLoggedAndRethrown(): void
    {
        // The batch runs to its commit(), which fails and leaves no transaction open: rolling back again would throw
        // in turn, hiding the cause
        $failure = new \RuntimeException('Commit failed');
        $this->runTheBatchToItsCommit();
        $this->entityManager->expects($this->once())->method('commit')->willThrowException($failure);
        $this->connection->method('isTransactionActive')->willReturn(false);
        $this->entityManager->expects($this->never())->method('rollback');

        $this->assertRethrows($failure);
        $this->assertTrue($this->log->hasErrorThatContains('Failure whilst trying to delete surveys of type'));
    }

    public function testARollbackThatFailsDoesNotMaskTheOriginalFailure(): void
    {
        $failure = $this->failInsideTheBatch();
        $this->connection->method('isTransactionActive')->willReturn(true);
        $this->entityManager->method('rollback')->willThrowException(new \RuntimeException('Rollback failed too'));

        $this->assertRethrows($failure);
        $this->assertTrue($this->log->hasErrorThatContains('Rollback failed'));
        $this->assertTrue($this->log->hasErrorThatContains('Failure whilst trying to delete surveys of type'));
    }

    // Fails at the first thing the batch does inside its transaction
    private function failInsideTheBatch(): \Error
    {
        $failure = new \Error('Failed part-way through the batch');
        $this->quarterHelperProvider->method('getQuarterHelperForDataCleanupBySurveyClass')->willThrowException($failure);

        return $failure;
    }

    // Lets the batch reach its commit(): nothing to delete, and the audit log query does nothing
    private function runTheBatchToItsCommit(): void
    {
        $quarterHelper = $this->createStub(QuarterHelperInterface::class);
        $quarterHelper->method('getStartOfQuarterOffset')->willReturn(new \DateTimeImmutable('2024-01-01'));
        $this->quarterHelperProvider->method('getQuarterHelperForDataCleanupBySurveyClass')->willReturn($quarterHelper);

        $this->entityManager->method('getRepository')->willReturn(
            new class extends EntityRepository implements SurveyDeletionInterface {
                public function __construct()
                {
                }

                #[\Override]
                public function getSurveysForDeletion(\DateTimeImmutable $before): array
                {
                    return [];
                }
            },
        );

        $queryBuilder = $this->createMock(QueryBuilder::class);
        foreach (['delete', 'where', 'andWhere', 'setParameter'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('getQuery')->willReturn($this->createStub(Query::class));
        $this->entityManager->method('createQueryBuilder')->willReturn($queryBuilder);
    }

    private function assertRethrows(\Throwable $failure): void
    {
        try {
            $this->utility->deleteOldSurveys();
            $this->fail('Expected the failure to be rethrown');
        } catch (\Throwable $thrown) {
            $this->assertSame($failure, $thrown);
        }
    }
}
