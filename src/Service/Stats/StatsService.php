<?php

declare(strict_types=1);

namespace App\Service\Stats;

use App\Entity\Category;
use App\Model\CategoryExpense;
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
}
