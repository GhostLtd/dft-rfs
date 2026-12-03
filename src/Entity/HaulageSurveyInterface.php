<?php

namespace App\Entity;

use DateTimeImmutable;

// This should be kept in sync with HaulageSurveyTrait
interface HaulageSurveyInterface extends SurveyInterface
{
    public function getSurveyPeriodStart(): ?DateTimeImmutable;
    public function setSurveyPeriodStart(?DateTimeImmutable $surveyPeriodStart): self;

    public function getSurveyPeriodEnd(): ?DateTimeImmutable;
    public function setSurveyPeriodEnd(?DateTimeImmutable $surveyPeriodEnd): self;

    public function getSurveyPeriodStartModifiedBy(string $modifier): ?DateTimeImmutable;
    public function getSurveyPeriodInDays(): ?int;

    public function getQualityAssured(): ?bool;
    public function setQualityAssured(?bool $qualityAssured): self;
 }
