<?php

declare(strict_types=1);

namespace App\Model;

final readonly class MonthlySavings
{
    public function __construct(
        public \DateTimeImmutable $month,
        public int $incomes,
        public int $expenses,
        public int $savings,
        public int $cumulative,
    ) {
    }
}
