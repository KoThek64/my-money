<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Recurrence;
use App\Enum\MovementKindEnum;
use App\Model\ActiveRecurrence;
use App\Model\RecurrenceList;
use App\Repository\RecurrenceRepository;
use App\Repository\TransactionRepository;
use Symfony\Component\Clock\ClockInterface;

readonly class RecurrenceListService
{
    public function __construct(
        private RecurrenceRepository $repository,
        private TransactionRepository $transactionRepository,
        private ClockInterface $clock,
        private OccurrenceDateService $occurrenceDateService,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    private function nextDate(Recurrence $recurrence): \DateTimeImmutable
    {
        $lastMonth = $recurrence->getLastGeneratedMonth() ?? throw new \LogicException();
        $nextMonth = new \DateTimeImmutable($lastMonth.'-01')->modify('+1 month');

        return $this->occurrenceDateService->occurrenceDateIn($recurrence, $nextMonth);
    }

    public function list(): RecurrenceList
    {
        $incomes = [];
        $expenses = [];
        $stopped = [];

        $incomesTotal = 0;
        $expensesTotal = 0;

        $now = $this->clock->now();
        $firstDay = $now->modify('first day of this month');
        $lastDay = $now->modify('last day of this month');

        $ids = array_flip($this->transactionRepository->findRecurrenceIdsWithOccurrenceBetween($firstDay, $lastDay));

        foreach ($this->repository->findAllOrderedByDay() as $recurrence) {
            if ($recurrence->getStoppedAt() instanceof \DateTimeImmutable) {
                $stopped[] = $recurrence;
                continue;
            }

            $activeRecurrence = new ActiveRecurrence(
                $recurrence,
                $this->nextDate($recurrence),
                isset($ids[(string) $recurrence->getId()])
            );

            $category = $recurrence->getCategory() ?? throw new \LogicException();
            if (MovementKindEnum::REVENU === $category->getType()) {
                $incomes[] = $activeRecurrence;
                $incomesTotal += $recurrence->getAmount();
            } else {
                $expenses[] = $activeRecurrence;
                $expensesTotal += $recurrence->getAmount();
            }
        }

        return new RecurrenceList(
            $incomes,
            $expenses,
            $incomesTotal,
            $expensesTotal,
            $stopped
        );
    }
}
