<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Recurrence;
use App\Enum\MovementKindEnum;
use App\Model\ActiveRecurrence;
use App\Model\RecurrenceList;
use App\Repository\RecurrenceRepository;

readonly class RecurrenceListService
{
    public function __construct(
        private RecurrenceRepository $repository,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    private function nextDate(Recurrence $recurrence): \DateTimeImmutable
    {
        $lastMonth = $recurrence->getLastGeneratedMonth() ?? throw new \LogicException();
        $day = $recurrence->getDayOfMonth() ?? throw new \LogicException();

        $nextMonth = new \DateTimeImmutable($lastMonth.'-01')->modify('+1 month');
        $lastDay = (int) $nextMonth->format('t');

        return $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('n'),
            min($day, $lastDay)
        );
    }

    public function list(): RecurrenceList
    {
        $incomes = [];
        $expenses = [];
        $stopped = [];

        $incomesTotal = 0;
        $expensesTotal = 0;

        foreach ($this->repository->findAllOrderedByDay() as $recurrence) {
            if ($recurrence->getStoppedAt() instanceof \DateTimeImmutable) {
                $stopped[] = $recurrence;
                continue;
            }

            $activeRecurrence = new ActiveRecurrence(
                $recurrence,
                $this->nextDate($recurrence)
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
