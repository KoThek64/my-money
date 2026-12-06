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

    private function lastHandledMonth(Recurrence $recurrence): string
    {
        $lastHandledMonth = $this->clock->now();
        $dayOfToday = (int) $lastHandledMonth->format('d');

        if ($dayOfToday <= $recurrence->getDayOfMonth()) {
            $lastHandledMonth = $lastHandledMonth->modify('first day of previous month');
        }

        return $lastHandledMonth->format('Y-m');
    }

    public function create(Recurrence $recurrence): void
    {
        $lastHandledMonth = $this->lastHandledMonth($recurrence);
        $recurrence->setLastGeneratedMonth($lastHandledMonth);

        $this->em->persist($recurrence);
        $this->em->flush();
    }

    public function stop(Recurrence $recurrence): void
    {
        $recurrence->setStoppedAt($recurrence->getStoppedAt() ?? $this->clock->now());
        $this->em->flush();
    }

    public function reactivate(Recurrence $recurrence): void
    {
        if (!$recurrence->getStoppedAt() instanceof \DateTimeImmutable) {
            return;
        }

        $lastHandledMonth = $this->lastHandledMonth($recurrence);
        $lastGeneratedMonth = $recurrence->getLastGeneratedMonth() ?? throw new \LogicException();
        $recurrence->setLastGeneratedMonth(max($lastGeneratedMonth, $lastHandledMonth));
        $recurrence->setStoppedAt(null);

        $this->em->flush();
    }

    public function edit(): void
    {
        $this->em->flush();
    }
}
