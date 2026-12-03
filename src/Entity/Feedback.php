<?php

namespace App\Entity;

use App\Repository\FeedbackRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: FeedbackRepository::class)]
class Feedback
{
    use IdTrait;

    public function getId(): ?string
    {
        return $this->id;
    }

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    #[Assert\NotNull(message: 'survey-feedback.experience-rating.not-null')]
    #[ORM\Column(type: Types::STRING, length: 50)]
    private ?string $experienceRating = null;

    #[Assert\NotNull(message: 'survey-feedback.has-completed-paper.not-null')]
    #[ORM\Column(type: Types::BOOLEAN)]
    private ?bool $hasCompletedPaperSurvey = null;

    #[Assert\Expression('!this.getHasCompletedPaperSurvey() || !is_empty(value)', message: 'survey-feedback.comparison-rating.not-null')]
    #[ORM\Column(type: Types::STRING, length: 50, nullable: true)]
    private ?string $comparisonRating = null;

    #[Assert\Expression('!this.getHasCompletedPaperSurvey() || !is_empty(value)', message: 'survey-feedback.time-to-complete.not-null')]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $timeToComplete = null;

    #[Assert\NotNull(message: 'survey-feedback.had-issues.not-null')]
    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $hadIssues = null;

    #[Assert\Expression("this.getHadIssues() != 'yes-unsolved' || !is_empty(value)", message: 'survey-feedback.time-to-complete.not-null')]
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $issueDetails = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comments = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $exportedAt = null;

    public function getExperienceRating(): ?string
    {
        return $this->experienceRating;
    }

    public function setExperienceRating(?string $experienceRating): self
    {
        $this->experienceRating = $experienceRating;
        return $this;
    }

    public function getHasCompletedPaperSurvey(): ?bool
    {
        return $this->hasCompletedPaperSurvey;
    }

    public function setHasCompletedPaperSurvey(?bool $hasCompletedPaperSurvey): self
    {
        $this->hasCompletedPaperSurvey = $hasCompletedPaperSurvey;
        return $this;
    }

    public function getComparisonRating(): ?string
    {
        return $this->comparisonRating;
    }

    public function setComparisonRating(?string $comparisonRating): self
    {
        $this->comparisonRating = $comparisonRating;
        return $this;
    }

    public function getTimeToComplete(): ?string
    {
        return $this->timeToComplete;
    }

    public function setTimeToComplete(?string $timeToComplete): self
    {
        $this->timeToComplete = $timeToComplete;
        return $this;
    }

    public function getHadIssues(): ?string
    {
        return $this->hadIssues;
    }

    public function setHadIssues(?string $hadIssues): self
    {
        $this->hadIssues = $hadIssues;
        return $this;
    }

    public function getIssueDetails(): ?string
    {
        return $this->issueDetails;
    }

    public function setIssueDetails(?string $issueDetails): self
    {
        $this->issueDetails = $issueDetails;
        return $this;
    }

    public function getComments(): ?string
    {
        return $this->comments;
    }

    public function setComments(?string $comments): self
    {
        $this->comments = $comments;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getExportedAt(): ?\DateTimeImmutable
    {
        return $this->exportedAt;
    }

    public function setExportedAt(?\DateTimeImmutable $exportedAt): self
    {
        $this->exportedAt = $exportedAt;
        return $this;
    }
}
