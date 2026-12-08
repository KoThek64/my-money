<?php

declare(strict_types=1);

namespace App\Service\Transaction;

use App\Model\MonthlySavings;
use App\Repository\TransactionRepository;
use Psr\Clock\ClockInterface;

final readonly class SavingsService
{
    public function __construct(
        private TransactionRepository $transactionRepository,
        private SignedAmountService $amountService,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<MonthlySavings>
     *
     * @throws \DateMalformedStringException
     */
    public function history(): array
    {
        $today = $this->clock->now();
        $firstDay = $this->transactionRepository->findFirstDateUntil($today);

        if (!$firstDay instanceof \DateTimeImmutable) {
            return [];
        }

        $start = $firstDay->modify('first day of this month');
        $end = $today->modify('last day of this month');

        $transactions = $this->transactionRepository->findBetween($start, $end);
        $months = [];

        foreach ($transactions as $transaction) {
            $date = $transaction->getDate();
            if (!$date instanceof \DateTimeImmutable) {
                continue;
            }

            $months[$date->format('Y-m')][] = $transaction;
        }

        $cumulative = 0;
        $result = [];
        $month = $start;

        while ($month->format('Y-m') <= $today->format('Y-m')) {
            $monthTransactions = $months[$month->format('Y-m')] ?? [];
            $totals = $this->amountService->totals($monthTransactions);
            $incomes = $totals->incomes;
            $expenses = $totals->expenses;

            $saving = $incomes - $expenses;
            $cumulative += $saving;
            $result[] = new MonthlySavings($month, $incomes, $expenses, $saving, $cumulative);

            $month = $month->modify('+1 month');
        }

        return $result;
    }
}
