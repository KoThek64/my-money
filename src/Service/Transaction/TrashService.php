<?php

declare(strict_types=1);

namespace App\Service\Transaction;

use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Model\TrashedTransaction;
use App\Repository\TransactionRepository;
use App\Service\Recurrence\CrudRecurrenceService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class TrashService
{
    private const int RETENTION_DAYS = 30;

    public function __construct(
        private ClockInterface $clock,
        private TransactionRepository $repository,
        private EntityManagerInterface $em,
        private CrudRecurrenceService $recurrenceService,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    private function retentionLimit(\DateTimeImmutable $midnight): \DateTimeImmutable
    {
        return $midnight->modify(sprintf('-%d days', self::RETENTION_DAYS));
    }

    /**
     * @return list<TrashedTransaction>
     *
     * @throws \DateMalformedStringException
     */
    public function list(): array
    {
        $midnight = $this->clock->now()->setTime(0, 0);
        $limit = $this->retentionLimit($midnight);

        $transactions = $this->repository->findTrashedSince($limit);

        $result = [];
        foreach ($transactions as $transaction) {
            $deletedAt = $transaction->getDeletedAt();
            if ($deletedAt instanceof \DateTimeImmutable) {
                $deletedAt = $deletedAt->setTime(0, 0);
                $daysAgo = $deletedAt->diff($midnight)->days;
                $daysLeft = self::RETENTION_DAYS - $daysAgo;

                $result[] = new TrashedTransaction($transaction, $daysAgo, $daysLeft);
            }
        }

        return $result;
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function findTrashed(Uuid $id): ?Transaction
    {
        $midnight = $this->clock->now()->setTime(0, 0);
        $limit = $this->retentionLimit($midnight);

        return $this->repository->findOneTrashedSince($id, $limit);
    }

    public function restore(Transaction $transaction, bool $reactivate = false): void
    {
        $transaction->setDeletedAt(null);
        $recurrence = $transaction->getRecurrence();

        if ($reactivate && $recurrence instanceof Recurrence) {
            $this->recurrenceService->markAsReactivated($recurrence);
        }
        $this->em->flush();
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function purge(): int
    {
        $midnight = $this->clock->now()->setTime(0, 0);
        $limit = $this->retentionLimit($midnight);

        return $this->repository->deleteTrashedBefore($limit);
    }
}
