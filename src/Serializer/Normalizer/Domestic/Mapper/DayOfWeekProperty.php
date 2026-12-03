<?php

namespace App\Serializer\Normalizer\Domestic\Mapper;

use App\Entity\Domestic\DayStop;
use App\Entity\Domestic\DaySummary;
use App\Serializer\Normalizer\Mapper\Mapper;

class DayOfWeekProperty implements Mapper
{
    #[\Override]
    public function getData($sourceData): ?string
    {
        /** @var DaySummary|DayStop $sourceData */

        try {
            /** @var \DateTimeImmutable $startDate */
            $startDate = $sourceData->getDay()->getResponse()->getSurvey()->getSurveyPeriodStart();
            $days = $sourceData->getDay()->getNumber() - 1;
            return $startDate->modify("+{$days} days")->format('D');
        } catch (\Throwable) {
            return null;
        }
    }
}