<?php

declare(strict_types=1);

namespace App\Service\Goal;

use App\Entity\Goal;
use App\Entity\Transaction;
use App\Enum\GaugeLevelEnum;
use App\Model\GoalOverview;
use App\Model\GoalProgress;
use App\Model\SavingsGoalProgress;
use App\Repository\TransactionRepository;
use App\Service\Transaction\SignedAmountService;
use Psr\Clock\ClockInterface;

final readonly class GoalProgressService
{
    public function __construct(
        private GoalListService $listService,
        private TransactionRepository $transactionRepository,
        private ClockInterface $clock,
        private SignedAmountService $amountService,
    ) {
    }

    private function levels(int $amount, int $spent): GaugeLevelEnum
    {
        if ($spent * 100 < $amount * 80) {
            return GaugeLevelEnum::OK;
        }
        if ($spent <= $amount) {
            return GaugeLevelEnum::WARNING;
        }

        return GaugeLevelEnum::DANGER;
    }

    public function month(int $year, int $month): GoalOverview
    {
        $goals = $this->listService->list();

        $first = $this->clock->now()->setDate($year, $month, 1);
        $last = $first->modify('last day of this month');

        $transactions = $this->transactionRepository->findBetween($first, $last);

        $totals = $this->amountService->totals($transactions);
        $incomes = $totals->incomes;
        $expenses = $totals->expenses;

        $global = null;
        if ($goals->global instanceof Goal) {
            $amount = $goals->global->getAmount() ?? throw new \LogicException();
            $global = new GoalProgress($goals->global, $expenses, $amount - $expenses, $this->levels($amount, $expenses));
        }

        $savings = null;
        if ($goals->savings instanceof Goal) {
            $amount = $goals->savings->getAmount() ?? throw new \LogicException();
            $saved = $incomes - $expenses;
            $savings = new SavingsGoalProgress($goals->savings, $saved, $saved >= $amount);
        }

        $categories = [];
        foreach ($goals->categories as $goal) {
            $categoryTransactions = array_values(array_filter($transactions, fn (Transaction $transaction): bool => $goal->getCategory() === $transaction->getCategory()));
            $categoryTotals = $this->amountService->totals($categoryTransactions);
            $categoryExpenses = $categoryTotals->expenses;

            $categoryAmount = $goal->getAmount() ?? throw new \LogicException();
            $remaining = $categoryAmount - $categoryExpenses;
            $level = $this->levels($categoryAmount, $categoryExpenses);

            $categories[] = new GoalProgress($goal, $categoryExpenses, $remaining, $level);
        }

        return new GoalOverview($global, $categories, $savings);
    }
}
