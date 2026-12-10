<?php

namespace App\Tests\Utility\Cleanup;

use App\Utility\Cleanup\LeftoverSweeper;
use App\Utility\Cleanup\SurveyDeleteUtility;
use App\Utility\Domestic\DeleteHelper as DomesticDeleteHelper;
use App\Utility\International\DeleteHelper as InternationalDeleteHelper;
use App\Utility\PreEnquiry\DeleteHelper as PreEnquiryDeleteHelper;
use App\Utility\Quarter\QuarterHelperProvider;
use App\Utility\RoRo\DeleteHelper as RoRoDeleteHelper;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The sweeps after the cleanup's batches: each one's count and duration is logged, and a failing one doesn't stop the
 * others, but is logged by name and fails the run.
 */
class SurveyDeleteUtilitySweepTest extends TestCase
{
    private LeftoverSweeper&MockObject $sweeper;
    private TestHandler $log;
    private SurveyDeleteUtility $utility;

    #[\Override]
    protected function setUp(): void
    {
        $this->sweeper = $this->createMock(LeftoverSweeper::class);
        $this->log = new TestHandler();
        $this->utility = new SurveyDeleteUtility(
            $this->createStub(EntityManagerInterface::class),
            new Logger('test', [$this->log]),
            $this->createStub(QuarterHelperProvider::class),
            $this->createStub(DomesticDeleteHelper::class),
            $this->createStub(InternationalDeleteHelper::class),
            $this->createStub(PreEnquiryDeleteHelper::class),
            $this->createStub(RoRoDeleteHelper::class),
            $this->sweeper,
        );
    }

    public function testEachSweepsCountAndDurationAreLogged(): void
    {
        $this->utility->setCurrentDateForTesting(new \DateTimeImmutable('2026-12-04 10:00'));
        $this->sweeper->expects($this->once())->method('deleteUnlinkedNotifyApiResponses')
            ->with(new \DateTimeImmutable('2026-12-02 10:00'))
            ->willReturn(26309);
        $this->sweeper->expects($this->once())->method('deleteUnusedInternationalCompanies')->willReturn(8752);
        $this->sweeper->expects($this->once())->method('deleteOrphanedAuditLogEntries')
            ->with(new \DateTimeImmutable('2026-12-02 10:00'))
            ->willReturn(3);

        $this->utility->sweepLeftovers();

        $this->assertTrue($this->log->hasNoticeThatMatches('/Deleted 26309 unlinked Notify API responses in \d+\.\d s/'));
        $this->assertTrue($this->log->hasNoticeThatMatches('/Deleted 8752 international companies without a survey in \d+\.\d s/'));
        $this->assertTrue($this->log->hasNoticeThatMatches('/Deleted 3 audit log entries of surveys that are gone in \d+\.\d s/'));
    }

    public function testAFailingSweepIsLoggedByNameAndFailsTheRunButTheOtherStillRuns(): void
    {
        $this->sweeper->method('deleteUnlinkedNotifyApiResponses')->willThrowException(new \RuntimeException('Lock wait timeout'));
        $this->sweeper->expects($this->once())->method('deleteUnusedInternationalCompanies')->willReturn(3);

        try {
            $this->utility->sweepLeftovers();
            $this->fail('Expected the failed sweep to fail the run');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed to delete unlinked Notify API responses', $e->getMessage());
        }

        $this->assertTrue($this->log->hasErrorThatContains('Failed to delete unlinked Notify API responses'));
        $this->assertTrue($this->log->hasNoticeThatContains('Deleted 3 international companies without a survey'));
    }
}
