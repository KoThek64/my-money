<?php

declare(strict_types=1);

namespace App\Service\Transaction;

use App\Entity\Transaction;
use App\Enum\MovementKindEnum;
use App\Model\DayHistory;
use App\Model\MonthHistory;
use App\Repository\TransactionRepository;
use Psr\Clock\ClockInterface;

final readonly class TransactionHistoryService
{
    public function __construct(
        private TransactionRepository $repository,
        private ClockInterface $clock,
        private SignedAmountService $amountService,
    ) {
    }

    public function month(int $year, int $month, ?MovementKindEnum $type = null): MonthHistory
    {
        $first = $this->clock->now()->setDate($year, $month, 1);
        $last = $first->modify('last day of this month');

        $transactions = $this->repository->findBetween($first, $last);

        $displayed = $transactions;
        if ($type instanceof MovementKindEnum) {
            $displayed = $this->repository->findBetween($first, $last, $type);
        }

        $days = $this->groupByDay($displayed);

        $totals = $this->amountService->totals($transactions);
        $expense = $totals->expenses;
        $income = $totals->incomes;

        $balance = $income - $expense;

        return new MonthHistory($first, $expense, $income, $balance, $days);
    }

    /**
     * @param list<Transaction> $transactions
     *
     * @return list<DayHistory>
     *
     * @throws \DateMalformedStringException
     */
    private function groupByDay(array $transactions): array
    {
        $byDate = [];
        foreach ($transactions as $transaction) {
            $date = $transaction->getDate();
            if (null === $date) {
                continue;
            }

            $byDate[$date->format('Y-m-d')][] = $transaction;
        }

        $days = [];
        foreach ($byDate as $key => $dayTransactions) {
            $totalDay = 0;
            foreach ($dayTransactions as $transaction) {
                $totalDay += $this->amountService->signedAmount($transaction);
            }
            $dayHistory = new DayHistory(new \DateTimeImmutable($key), $dayTransactions, $totalDay);
            $days[] = $dayHistory;
        }

        return $days;
    }
}
