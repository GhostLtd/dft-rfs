<?php

namespace App\Entity\Utility;

use App\Entity\IdTrait;
use App\Repository\MaintenanceWarningRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: MaintenanceWarningRepository::class)]
class MaintenanceWarning
{
    use IdTrait;

    #[Assert\NotBlank(message: 'Provide a date/time')]
    #[Assert\GreaterThan('now', message: 'Provide a date/time in the future')]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $start = null;

    #[Assert\NotBlank(message: 'Provide a time')]
    #[ORM\Column(type: Types::TIME_IMMUTABLE)]
    private ?\DateTimeImmutable $end = null;

    public function getStart(): ?\DateTimeImmutable
    {
        return $this->start;
    }

    public function setStart(?\DateTimeImmutable $start): self
    {
        $this->start = $start;
        return $this;
    }

    public function getStartTime(): ?\DateTimeImmutable
    {
        if (!$this->getStart()) return null;
        return new \DateTimeImmutable($this->getStart()->format('H:i:s'));
    }

    public function getEnd(): ?\DateTimeImmutable
    {
        return $this->end;
    }

    public function setEnd(?\DateTimeImmutable $end): self
    {
        $this->end = $end;
        return $this;
    }
}
