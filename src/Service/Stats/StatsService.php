<?php

declare(strict_types=1);

namespace App\Service\Stats;

use App\Entity\Category;
use App\Entity\Transaction;
use App\Model\CategoryExpense;
use App\Model\CumulativeExpenses;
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
     * @param array<string, list<Transaction>> $days
     *
     * @return list<int>
     *
     * @throws \DateMalformedStringException
     */
    private function cumulate(array $days, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $sum = 0;
        $result = [];
        $day = $from;

        while ($day->format('Y-m-d') <= $to->format('Y-m-d')) {
            $sum += $this->amountService->totals($days[$day->format('Y-m-d')] ?? [])->expenses;
            $result[] = $sum;
            $day = $day->modify('+1 day');
        }

        return $result;
    }

    /**
     * @param list<Transaction> $transactions
     *
     * @return array<string, list<Transaction>>
     */
    private function groupByDate(array $transactions, string $format): array
    {
        $groups = [];
        foreach ($transactions as $transaction) {
            $date = $transaction->getDate();
            if (!$date instanceof \DateTimeImmutable) {
                continue;
            }

            $groups[$date->format($format)][] = $transaction;
        }

        return $groups;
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

        $months = $this->groupByDate($transactions, 'Y-m');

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

    /**
     * @throws \DateMalformedStringException
     */
    public function cumulativeExpenses(): CumulativeExpenses
    {
        $today = $this->clock->now();
        $month = $today->modify('first day of this month');

        $previousFirst = $month->modify('-1 month');
        $previousLast = $month->modify('-1 day');

        $transactions = $this->transactionRepository->findBetween($previousFirst, $today);
        $days = $this->groupByDate($transactions, 'Y-m-d');

        $current = $this->cumulate($days, $month, $today);
        $previous = $this->cumulate($days, $previousFirst, $previousLast);

        $day = min(count($current), count($previous));

        $spent = $current[count($current) - 1];
        $spentLastMonth = $previous[$day - 1];

        return new CumulativeExpenses($month, $current, $previous, $spent - $spentLastMonth);
    }
}
