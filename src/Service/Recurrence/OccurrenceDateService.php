<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Recurrence;

readonly class OccurrenceDateService
{
    public function occurrenceDateIn(Recurrence $recurrence, \DateTimeImmutable $month): \DateTimeImmutable
    {
        $day = $recurrence->getDayOfMonth() ?? throw new \LogicException();
        $lastDay = (int) $month->format('t');

        return $month->setDate(
            (int) $month->format('Y'),
            (int) $month->format('n'),
            min($day, $lastDay)
        );
    }
}
