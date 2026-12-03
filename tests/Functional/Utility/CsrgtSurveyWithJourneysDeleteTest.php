<?php

namespace App\Tests\Functional\Utility;

use App\Entity\Embeddable\Distance;
use App\Entity\Domestic\Day;
use App\Entity\Domestic\DayStop;
use App\Entity\Domestic\DaySummary;
use App\Entity\Domestic\Survey;
use App\Entity\Domestic\SurveyResponse;
use App\Tests\DataFixtures\Domestic\DayStopFixtures;
use App\Tests\DataFixtures\Domestic\DaySummaryFixtures;
use App\Tests\Functional\AbstractFunctionalTestCase;
use App\Utility\Cleanup\SurveyDeleteUtility;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deleting an old CSRGT survey whose days carry quality flags: deleting the response's days used to make the quality
 * flag recompute run over the deleted response, whose days' ids Doctrine had nulled, and the cleanup failed (from
 * 2026-11-08 on dev; see local/2026-12-03-survey-cleanup-quality-flag-crash-plan.md).
 */
class CsrgtSurveyWithJourneysDeleteTest extends AbstractFunctionalTestCase
{
    public function testDeletesAnOldSurveyWhoseDaysHaveQualityFlags(): void
    {
        $this->loadFixtures([DayStopFixtures::class, DaySummaryFixtures::class]);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        // A stop with no distance travelled counts as zero distance (ZeroDistanceStopCheck), and a summary day that
        // carried nothing over a distance is a whole empty day (WholeDayEmptyCheck): one flag for each day
        $stop = $this->fixtureReferenceRepository->getReference('day-stop:simple:1', DayStop::class);
        $stop->setDistanceTravelled((new Distance())->setUnit(Distance::UNIT_MILES));
        $summary = $this->fixtureReferenceRepository->getReference('day-summary:simple:2', DaySummary::class);
        $summary->setWeightOfGoodsLoaded(0)->setWeightOfGoodsUnloaded(0);
        $entityManager->flush();

        $response = $this->fixtureReferenceRepository->getReference('response:simple', SurveyResponse::class);
        $this->assertSame(2, $response->getQualityFlagCount(), 'Precondition: both days are flagged');

        $surveyId = $response->getSurvey()->getId();
        $responseId = $response->getId();
        $dayIds = array_map(fn(Day $day) => $day->getId(), $response->getDays()->getValues());
        $stopIds = array_map(fn(DayStop $stop) => $stop->getId(), $stop->getDay()->getStops()->getValues());
        $summaryId = $summary->getId();
        $entityManager->clear();

        // The survey period ended 2021-05-10: eight quarters before 2024 Q1, so it's due for deletion
        $deleteUtility = static::getContainer()->get(SurveyDeleteUtility::class);
        $this->assertInstanceOf(SurveyDeleteUtility::class, $deleteUtility);
        $this->assertSame(1, $deleteUtility
            ->setCurrentDateForTesting(new \DateTimeImmutable('2024-01-01'))
            ->deleteOldSurveys());

        $entityManager->clear();
        $this->assertNull($entityManager->find(Survey::class, $surveyId));
        $this->assertNull($entityManager->find(SurveyResponse::class, $responseId));
        foreach ($dayIds as $dayId) {
            $this->assertNull($entityManager->find(Day::class, $dayId));
        }
        foreach ($stopIds as $stopId) {
            $this->assertNull($entityManager->find(DayStop::class, $stopId));
        }
        $this->assertNull($entityManager->find(DaySummary::class, $summaryId));
    }
}
