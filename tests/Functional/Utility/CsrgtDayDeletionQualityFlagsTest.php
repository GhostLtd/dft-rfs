<?php

namespace App\Tests\Functional\Utility;

use App\Entity\Domestic\Day;
use App\Entity\Domestic\DayStop;
use App\Entity\Domestic\DaySummary;
use App\Entity\Domestic\SurveyResponse;
use App\Entity\Embeddable\Distance;
use App\Tests\DataFixtures\Domestic\DayStopFixtures;
use App\Tests\DataFixtures\Domestic\DaySummaryFixtures;
use App\Tests\Functional\AbstractFunctionalTestCase;
use App\Utility\Domestic\DeleteHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression: deleting a flagged day from a survey that's kept (the admin's "delete stop" and "delete day summary")
 * recomputes the response's quality flags without it. Doctrine takes the deleted day out of the response's days
 * before the recompute, whether they were loaded beforehand or not.
 */
class CsrgtDayDeletionQualityFlagsTest extends AbstractFunctionalTestCase
{
    private EntityManagerInterface $entityManager;
    private DeleteHelper $deleteHelper;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $deleteHelper = static::getContainer()->get(DeleteHelper::class);
        $this->assertInstanceOf(DeleteHelper::class, $deleteHelper);
        $this->deleteHelper = $deleteHelper;
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function daysLoaded(): array
    {
        return ['days loaded beforehand' => [true], 'days lazy-loaded' => [false]];
    }

    #[DataProvider('daysLoaded')]
    public function testDeletingTheLastStopOfAFlaggedDay(bool $preloadDays): void
    {
        $this->loadFixtures([DayStopFixtures::class]);
        // Leave the day one stop, with no distance travelled: flagged by ZeroDistanceStopCheck
        $this->deleteHelper->deleteDayStop($this->fixtureReferenceRepository->getReference('day-stop:simple:2', DayStop::class));
        $stop = $this->fixtureReferenceRepository->getReference('day-stop:simple:1', DayStop::class);
        $stop->setDistanceTravelled((new Distance())->setUnit(Distance::UNIT_MILES));
        $this->entityManager->flush();

        [$responseId, $dayId] = $this->assertFlaggedAndReload($stop->getDay(), $preloadDays);

        $this->deleteHelper->deleteDayStop($this->entityManager->find(DayStop::class, $stop->getId()));

        $this->assertDayGoneAndFlagsRecomputed($responseId, $dayId);
    }

    #[DataProvider('daysLoaded')]
    public function testDeletingTheSummaryOfAFlaggedDay(bool $preloadDays): void
    {
        $this->loadFixtures([DaySummaryFixtures::class]);
        // A summary that carried nothing over a distance: flagged by WholeDayEmptyCheck
        $summary = $this->fixtureReferenceRepository->getReference('day-summary:simple:2', DaySummary::class);
        $summary->setWeightOfGoodsLoaded(0)->setWeightOfGoodsUnloaded(0);
        $this->entityManager->flush();

        [$responseId, $dayId] = $this->assertFlaggedAndReload($summary->getDay(), $preloadDays);

        $this->deleteHelper->deleteDaySummary($this->entityManager->find(DaySummary::class, $summary->getId()));

        $this->assertDayGoneAndFlagsRecomputed($responseId, $dayId);
    }

    /**
     * @return array{string, string} The response's and the day's ids
     */
    private function assertFlaggedAndReload(Day $day, bool $preloadDays): array
    {
        $response = $day->getResponse();
        $this->assertSame(1, $response?->getQualityFlagCount(), 'Precondition: the day is flagged');
        $this->assertNotEmpty($response->getQualityFlagSignature(), 'Precondition: the day is flagged');
        $ids = [$response->getId(), $day->getId()];

        $this->entityManager->clear();
        if ($preloadDays) {
            $this->entityManager->find(SurveyResponse::class, $ids[0])?->getDays()->count();
        }

        return $ids;
    }

    private function assertDayGoneAndFlagsRecomputed(string $responseId, string $dayId): void
    {
        $this->entityManager->clear();
        $this->assertNull($this->entityManager->find(Day::class, $dayId));
        $response = $this->entityManager->find(SurveyResponse::class, $responseId);
        $this->assertNotNull($response);
        $this->assertSame(0, $response->getQualityFlagCount());
        // An empty flag set's signature: a stale one would still name the deleted day's flag
        $this->assertSame('', $response->getQualityFlagSignature());
    }
}
