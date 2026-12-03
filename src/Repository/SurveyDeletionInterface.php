<?php

namespace App\Repository;

interface SurveyDeletionInterface
{
    public function getSurveysForDeletion(\DateTimeImmutable $before): array;
}