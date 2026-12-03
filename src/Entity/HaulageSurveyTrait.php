<?php

namespace App\Entity;

use App\Form\Validator as AppAssert;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

// PHPstorm indicates this isn't needed, but it is

trait HaulageSurveyTrait {
    use SurveyTrait;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $qualityAssured;

    /**
     * N.B. The "add_survey" group is used by both international and domestic
     */
    #[Assert\NotNull(message: 'common.date.not-null', groups: ['add_survey', 'import_survey'])]
    #[AppAssert\GreaterThanOrEqualDate("midnight -14 weeks", groups: ['add_survey'])]
    #[AppAssert\GreaterThanOrEqualDate("midnight", groups: ['import_survey_non_historical'])]
    #[AppAssert\LessThanOrEqualDate("midnight +4 weeks", groups: ['import_survey_non_historical'])]
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $surveyPeriodStart = null;

    #[Assert\Expression('this.getSurveyPeriodEnd() >= this.getSurveyPeriodStart()', groups: ['add_international_survey'], message: 'common.survey.period-end.after-start')]
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $surveyPeriodEnd = null;

    public function getSurveyPeriodStart(): ?DateTimeImmutable
    {
        return $this->surveyPeriodStart;
    }

    public function setSurveyPeriodStart(?DateTimeImmutable $surveyPeriodStart): self
    {
        $this->surveyPeriodStart = $surveyPeriodStart;
        return $this;
    }

    public function getSurveyPeriodStartModifiedBy(string $modifier): ?DateTimeImmutable
    {
        if (is_null($this->surveyPeriodStart)) return null;
        return $this->surveyPeriodStart->modify($modifier);
    }

    public function getSurveyPeriodEnd(): ?DateTimeImmutable
    {
        return $this->surveyPeriodEnd;
    }

    public function setSurveyPeriodEnd(?DateTimeImmutable $surveyPeriodEnd): self
    {
        $this->surveyPeriodEnd = $surveyPeriodEnd;
        return $this;
    }

    public function getSurveyPeriodInDays(): ?int
    {
        if (!$this->surveyPeriodEnd || !$this->surveyPeriodStart) {
            return null;
        }

        return $this->getSurveyPeriodEnd()->diff($this->surveyPeriodStart)->days + 1;
    }

    public function getQualityAssured(): ?bool
    {
        return $this->qualityAssured;
    }

    public function setQualityAssured(?bool $qualityAssured): self
    {
        $this->qualityAssured = $qualityAssured;
        return $this;
    }
}
