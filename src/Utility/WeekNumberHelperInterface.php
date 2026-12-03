<?php

namespace App\Utility;

use DateTimeImmutable;
use DateTimeInterface;

interface WeekNumberHelperInterface
{
    public static function getFirstDayOfWeek(bool $shortName): string;
    public static function getFirstDayOfYear(int $year): DateTimeImmutable;
    public static function getFirstDayOfYearForDate(DateTimeInterface $dateTime): DateTimeImmutable;
    public static function getDateForYearAndWeek(int $year, int $yearlyWeekNumber): ?DateTimeImmutable;
    public static function getYearlyWeekNumberAndYear(DateTimeInterface $dateTime): array;
    public static function getLastDayOfYear(int $year): DateTimeImmutable;
}
