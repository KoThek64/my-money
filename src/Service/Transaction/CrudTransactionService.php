<?php

declare(strict_types=1);

namespace App\Service\Transaction;

use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Service\Recurrence\CrudRecurrenceService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

readonly class CrudTransactionService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private CrudRecurrenceService $service,
    ) {
    }

    public function prepare(): Transaction
    {
        $transaction = new Transaction();
        $transaction->setDate($this->clock->now());

        return $transaction;
    }

    public function create(Transaction $transaction, bool $repeatMonthly = false): void
    {
        if ($repeatMonthly) {
            $recurrence = $this->service->createFromTransaction($transaction);
            $transaction->setRecurrence($recurrence);
        }

        $this->em->persist($transaction);
        $this->em->flush();
    }

    public function edit(): void
    {
        $this->em->flush();
    }

    public function delete(Transaction $transaction): void
    {
        $recurrence = $transaction->getRecurrence();
        if ($recurrence instanceof Recurrence) {
            $this->service->markAsStopped($recurrence);
        }

        $transaction->setDeletedAt($this->clock->now());
        $this->em->flush();
    }
}
