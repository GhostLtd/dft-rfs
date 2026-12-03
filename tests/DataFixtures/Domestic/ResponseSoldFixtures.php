<?php

namespace App\Tests\DataFixtures\Domestic;

use App\Entity\Domestic\SurveyResponse;
use App\Entity\SurveyStateInterface;
use Doctrine\Persistence\ObjectManager;

class ResponseSoldFixtures extends AbstractResponseFixtures
{
    #[\Override]
    public function load(ObjectManager $manager): void
    {
        $response = (new SurveyResponse())
            ->setIsInPossessionOfVehicle(SurveyResponse::IN_POSSESSION_SOLD)
            ->setNewOwnerEmail('test@example.com')
            ->setNewOwnerName('Tester')
            ->setNewOwnerTelephone('12345')
            ->setUnableToCompleteDate(new \DateTimeImmutable('now - 2 days'));

        $this->loadSurveyAndVehicle($manager, $response, SurveyStateInterface::STATE_CLOSED);
    }

    #[\Override]
    public function getDependencies(): array
    {
        return [SurveyFixtures::class];
    }
}