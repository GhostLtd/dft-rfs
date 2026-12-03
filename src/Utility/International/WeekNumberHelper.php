<?php

namespace App\Utility\International;

use App\Utility\AbstractWeekNumberHelper;
use DateTimeImmutable;

class WeekNumberHelper extends AbstractWeekNumberHelper
{
    protected const WEEK_ZERO = '1991-09-22';

    #[\Override]
    public static function getFirstDayOfWeek(bool $shortName): string
    {
        return $shortName ? 'Sun' : 'Sunday';
    }

    public static function getWeekNumber(\DateTimeInterface $date): int
    {
        return intval(floor($date->diff(new DateTimeImmutable(self::WEEK_ZERO))->days / 7));
    }

    public static function getDateForWeekNumber(int $weekNumber): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::WEEK_ZERO))->modify("+{$weekNumber} weeks");
    }
}