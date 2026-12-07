<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Recurrence;
use App\Entity\Transaction;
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

    public function createFromTransaction(Transaction $transaction): Recurrence
    {
        $recurrence = new Recurrence();
        $recurrence->setUser($transaction->getUser())
            ->setCategory($transaction->getCategory())
            ->setAmount($transaction->getAmount())
            ->setLabel($transaction->getLabel());

        $date = $transaction->getDate();
        if (!$date instanceof \DateTimeImmutable) {
            throw new \LogicException();
        }
        $recurrence->setDayOfMonth((int) $date->format('d'));

        $transactionMonth = $date->format('Y-m');
        $alreadyTreatedMonth = $this->lastHandledMonth($recurrence);
        $recurrence->setLastGeneratedMonth(max($transactionMonth, $alreadyTreatedMonth));

        $this->em->persist($recurrence);

        return $recurrence;
    }

    public function markAsStopped(Recurrence $recurrence): void
    {
        $recurrence->setStoppedAt($recurrence->getStoppedAt() ?? $this->clock->now());
    }

    public function stop(Recurrence $recurrence): void
    {
        $this->markAsStopped($recurrence);
        $this->em->flush();
    }

    public function markAsReactivated(Recurrence $recurrence): void
    {
        if (!$recurrence->getStoppedAt() instanceof \DateTimeImmutable) {
            return;
        }

        $lastHandledMonth = $this->lastHandledMonth($recurrence);
        $lastGeneratedMonth = $recurrence->getLastGeneratedMonth() ?? throw new \LogicException();
        $recurrence->setLastGeneratedMonth(max($lastGeneratedMonth, $lastHandledMonth));
        $recurrence->setStoppedAt(null);
    }

    public function reactivate(Recurrence $recurrence): void
    {
        $this->markAsReactivated($recurrence);
        $this->em->flush();
    }

    public function edit(): void
    {
        $this->em->flush();
    }
}
