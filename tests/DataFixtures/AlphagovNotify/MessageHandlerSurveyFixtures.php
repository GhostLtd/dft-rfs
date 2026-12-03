<?php

namespace App\Tests\DataFixtures\AlphagovNotify;

use App\Entity\Domestic\Survey;
use App\Entity\PasscodeUser;
use App\Entity\SurveyStateInterface;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

class MessageHandlerSurveyFixtures extends Fixture
{
    #[\Override]
    public function load(ObjectManager $manager): void
    {
        $survey = new Survey();
        $survey
            ->setSurveyPeriodStart(new \DateTimeImmutable('2021-05-01'))
            ->setSurveyPeriodEnd(new \DateTimeImmutable('2021-05-10'))
            ->setIsNorthernIreland(true)
            ->setRegistrationMark('AB01 ABC')
            ->setPasscodeUser((new PasscodeUser())->setUsername('10000002')->setPlainPassword('test'))
            ->setState(SurveyStateInterface::STATE_INVITATION_PENDING);
        $manager->persist($survey);
        $this->addReference('survey:notify-message-handler', $survey);
        $manager->flush();
    }
}