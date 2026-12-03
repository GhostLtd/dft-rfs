<?php

namespace App\Tests\DataFixtures\Domestic;

use App\Entity\Domestic\SurveyResponse;
use App\Entity\SurveyStateInterface;
use Doctrine\Persistence\ObjectManager;

class ResponseOnHireFixtures extends AbstractResponseFixtures
{
    #[\Override]
    public function load(ObjectManager $manager): void
    {
        $response = (new SurveyResponse())
            ->setIsInPossessionOfVehicle(SurveyResponse::IN_POSSESSION_ON_HIRE)
            ->setHireeEmail('test@example.com')
            ->setHireeName('Tester')
            ->setHireeTelephone('12345')
            ->setUnableToCompleteDate(new \DateTimeImmutable('now - 2 days'));

        $survey = $this->loadSurveyAndVehicle($manager, $response, SurveyStateInterface::STATE_CLOSED);
        $survey->setSurveyPeriodStart(new \DateTimeImmutable('next monday'));
        $survey->setSurveyPeriodEnd(new \DateTimeImmutable('1 week next monday'));
        $manager->flush();
    }

    #[\Override]
    public function getDependencies(): array
    {
        return [SurveyFixtures::class];
    }
}