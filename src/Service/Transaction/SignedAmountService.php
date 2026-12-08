<?php

declare(strict_types=1);

namespace App\Service\Transaction;

use App\Entity\Category;
use App\Entity\Transaction;
use App\Enum\MovementKindEnum;
use App\Model\Totals;
use Psr\Clock\ClockInterface;

final readonly class SignedAmountService
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function signedAmount(Transaction $transaction): int
    {
        $date = $transaction->getDate();
        if (!$date instanceof \DateTimeImmutable) {
            return 0;
        }
        $today = $this->clock->now();

        if ($date->format('Y-m-d') > $today->format('Y-m-d')) {
            return 0;
        }

        $amount = $transaction->getAmount();
        if (null === $amount) {
            return 0;
        }

        $category = $transaction->getCategory();

        if (!$category instanceof Category) {
            return 0;
        }

        $type = $category->getType();
        if (MovementKindEnum::DEPENSE === $type) {
            return -$amount;
        }

        return $amount;
    }

    /**
     * @param list<Transaction> $transactions
     */
    public function totals(array $transactions): Totals
    {
        $incomes = 0;
        $expenses = 0;

        foreach ($transactions as $transaction) {
            $amount = $this->signedAmount($transaction);

            if ($amount < 0) {
                $expenses -= $amount;
            } elseif ($amount > 0) {
                $incomes += $amount;
            }
        }

        return new Totals($incomes, $expenses);
    }
}
