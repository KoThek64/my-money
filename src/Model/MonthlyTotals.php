<?php

declare(strict_types=1);

namespace App\Model;

final readonly class MonthlyTotals
{
    public function __construct(
        public \DateTimeImmutable $month,
        public int $incomes,
        public int $expenses,
    ) {
    }
}
