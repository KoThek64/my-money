<?php

declare(strict_types=1);

namespace App\Service\Stats;

use App\Entity\Category;
use App\Model\CategoryExpense;
use App\Model\MonthlyTotals;
use App\Model\Totals;
use App\Repository\TransactionRepository;
use App\Service\Transaction\SignedAmountService;
use Psr\Clock\ClockInterface;

final readonly class StatsService
{
    public function __construct(
        private TransactionRepository $transactionRepository,
        private ClockInterface $clock,
        private SignedAmountService $amountService,
    ) {
    }

    private function monthNumber(\DateTimeImmutable $date): int
    {
        return (int) $date->format('Y') * 12 + (int) $date->format('n');
    }

    /**
     * @return list<CategoryExpense>
     *
     * @throws \DateMalformedStringException
     */
    public function expensesByCategory(int $year, int $month): array
    {
        $first = $this->clock->now()->setDate($year, $month, 1);
        $last = $first->modify('last day of this month');
        $transactions = $this->transactionRepository->findBetween($first, $last);

        $groups = [];
        $categories = [];
        foreach ($transactions as $transaction) {
            $category = $transaction->getCategory();

            if (!$category instanceof Category) {
                continue;
            }

            $idCategory = $category->getId()?->toRfc4122() ?? throw new \LogicException();
            $groups[$idCategory][] = $transaction;
            $categories[$idCategory] = $category;
        }

        $result = [];
        foreach ($groups as $idCategory => $group) {
            $expenses = $this->amountService->totals($group)->expenses;
            if (0 === $expenses) {
                continue;
            }
            $result[] = new CategoryExpense($categories[$idCategory], $expenses);
        }

        usort($result, fn (CategoryExpense $a, CategoryExpense $b): int => $b->amount <=> $a->amount ?: $a->category->getName() <=> $b->category->getName());

        return $result;
    }

    /**
     * @return list<MonthlyTotals>
     *
     * @throws \DateMalformedStringException
     */
    public function monthly(int $year): array
    {
        $first = $this->clock->now()->setDate($year, 1, 1);
        $last = $first->setDate($year, 12, 31);
        $transactions = $this->transactionRepository->findBetween($first, $last);

        $months = [];
        foreach ($transactions as $transaction) {
            $date = $transaction->getDate();
            if (!$date instanceof \DateTimeImmutable) {
                continue;
            }

            $months[$date->format('Y-m')][] = $transaction;
        }

        $result = [];
        $month = $first;
        while ((int) $month->format('Y') === $year) {
            $monthTransactions = $months[$month->format('Y-m')] ?? [];
            $totals = $this->amountService->totals($monthTransactions);
            $result[] = new MonthlyTotals($month, $totals->incomes, $totals->expenses);
            $month = $month->modify('+1 month');
        }

        return $result;
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function average(?int $months = null): ?Totals
    {
        $today = $this->clock->now();
        $firstDate = $this->transactionRepository->findFirstDateUntil($today);

        if (!$firstDate instanceof \DateTimeImmutable) {
            return null;
        }

        $end = $today->modify('first day of this month');
        $endNo = $this->monthNumber($end);
        $firstNo = $this->monthNumber($firstDate);

        $startNo = null === $months ? $firstNo : max($firstNo, $endNo - $months);
        $count = $endNo - $startNo;

        if ($count <= 0) {
            return null;
        }

        $start = $end->modify("-$count months");
        $last = $end->modify('-1 day');
        $transactions = $this->transactionRepository->findBetween($start, $last);
        $totals = $this->amountService->totals($transactions);

        return new Totals((int) round($totals->incomes / $count), (int) round($totals->expenses / $count));
    }
}
