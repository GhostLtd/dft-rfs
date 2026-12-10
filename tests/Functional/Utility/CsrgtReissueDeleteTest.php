<?php

namespace App\Tests\Functional\Utility;

use App\Entity\Domestic\Survey;
use App\Entity\Embeddable\LongAddress;
use App\Entity\SurveyStateInterface;
use App\Tests\Functional\AbstractFunctionalTestCase;
use App\Utility\Cleanup\SurveyDeleteUtility;
use App\Utility\Quarter\QuarterHelperProvider;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A reissued CSRGT survey is deleted with its original (the reissue cascades from it), so an original is kept, past its
 * own retention point, until its reissue is due too. A reissue due first goes on its own, without Doctrine putting it
 * back: the surviving original used to hold on to it, and persisted it again under a new ID.
 */
class CsrgtReissueDeleteTest extends AbstractFunctionalTestCase
{
    private const string CLOCK = '2021-01-01 00:00:00';

    private EntityManagerInterface $entityManager;
    private \DateTimeImmutable $cutoff;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        // The cleanup's own cutoff: a survey is due if its period ended before it
        $quarterHelpers = static::getContainer()->get(QuarterHelperProvider::class);
        $this->assertInstanceOf(QuarterHelperProvider::class, $quarterHelpers);
        $this->cutoff = $quarterHelpers->getQuarterHelperForDataCleanupBySurveyClass(Survey::class)
            ->getStartOfQuarterOffset(-8, new \DateTimeImmutable(self::CLOCK));

        $this->loadFixtures([]);
    }

    public function testAnOriginalIsKeptWhileItsReissueIsNotDue(): void
    {
        [$original, $reissue] = $this->originalAndReissue($this->due(), $this->notDue());

        $this->cleanUp();

        $this->assertSurveysRemain([$original, $reissue]);
    }

    public function testAnOriginalIsKeptWhileItsReissueEndsExactlyOnTheCutoff(): void
    {
        [$original, $reissue] = $this->originalAndReissue($this->due(), $this->cutoff);

        $this->cleanUp();

        $this->assertSurveysRemain([$original, $reissue]);
    }

    public function testAnOriginalAndItsReissueGoTogetherOnceBothAreDue(): void
    {
        $this->originalAndReissue($this->due(), $this->due());

        $this->cleanUp();

        $this->assertSurveysRemain([]);
    }

    public function testAnOriginalWithoutAReissueIsDeletedWhenDue(): void
    {
        $this->survey($this->due());
        $this->entityManager->flush();

        $this->cleanUp();

        $this->assertSurveysRemain([]);
    }

    public function testAReissueDueBeforeItsOriginalGoesOnItsOwnAndStaysGone(): void
    {
        // A reissue can be given an earlier start than its original's
        [$original] = $this->originalAndReissue($this->notDue(), $this->due());

        $this->cleanUp();

        // Exactly one survey is left, the original (not the reissue put back under a new ID), with no reissue
        $this->assertSurveysRemain([$original]);
        $this->assertNull($this->entityManager->find(Survey::class, $original)?->getReissuedSurvey());
    }

    private function due(): \DateTimeImmutable
    {
        return $this->cutoff->modify('-1 day');
    }

    private function notDue(): \DateTimeImmutable
    {
        return $this->cutoff->modify('+1 month');
    }

    /**
     * @return array{string, string} The original's and the reissue's IDs
     */
    private function originalAndReissue(\DateTimeImmutable $originalPeriodEnd, \DateTimeImmutable $reissuePeriodEnd): array
    {
        $original = $this->survey($originalPeriodEnd)->setState(Survey::STATE_REISSUED);
        $reissue = $this->survey($reissuePeriodEnd);
        $original->setReissuedSurvey($reissue);
        $this->entityManager->flush();

        return [$original->getId(), $reissue->getId()];
    }

    private function survey(\DateTimeImmutable $periodEnd): Survey
    {
        $survey = (new Survey())
            ->setSurveyPeriodStart($periodEnd->modify('-6 days'))
            ->setSurveyPeriodEnd($periodEnd)
            ->setIsNorthernIreland(false)
            ->setRegistrationMark('AB01ABC')
            ->setInvitationAddress((new LongAddress())->setLine1('Whatever'))
            ->setState(SurveyStateInterface::STATE_CLOSED);
        $this->entityManager->persist($survey);

        return $survey;
    }

    private function cleanUp(): void
    {
        $this->entityManager->clear();
        $deleteUtility = static::getContainer()->get(SurveyDeleteUtility::class);
        $this->assertInstanceOf(SurveyDeleteUtility::class, $deleteUtility);
        $deleteUtility->setCurrentDateForTesting(new \DateTimeImmutable(self::CLOCK))->deleteOldSurveys();
        $this->entityManager->clear();
    }

    /**
     * @param list<string> $ids
     */
    private function assertSurveysRemain(array $ids): void
    {
        $remaining = array_map(fn(Survey $survey) => $survey->getId(), $this->entityManager->getRepository(Survey::class)->findAll());
        $this->assertEqualsCanonicalizing($ids, $remaining);
    }
}
