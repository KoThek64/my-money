<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Recurrence;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

readonly class CrudRecurrenceService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function create(Recurrence $recurrence): void
    {
        $lastHandledMonth = $this->clock->now();
        $dayOfToday = (int) $lastHandledMonth->format('d');

        if ($dayOfToday <= $recurrence->getDayOfMonth()) {
            $lastHandledMonth = $lastHandledMonth->modify('first day of previous month');
        }

        $recurrence->setLastGeneratedMonth($lastHandledMonth->format('Y-m'));

        $this->em->persist($recurrence);
        $this->em->flush();
    }
}
