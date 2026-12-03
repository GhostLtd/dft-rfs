<?php

namespace App\Tests\DataFixtures\International\TripDistanceDisabled;

use App\Entity\International\Survey;
use Doctrine\Persistence\ObjectManager;

trait DistanceDisabledSurveyTrait
{
    protected function updateSurveyDates(ObjectManager $manager, Survey $survey): void
    {
        $start = (new \DateTimeImmutable(Survey::DISABLE_TRIP_DISTANCE_FROM_SURVEY_PERIOD_START_DATE . ' midnight'))
            ->modify('first day of next month');
        $survey->setSurveyPeriodStart($start);
        $survey->setSurveyPeriodEnd($start->modify('+10 days'));

        $manager->flush();
    }
}