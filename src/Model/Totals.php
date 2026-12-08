<?php

declare(strict_types=1);

namespace App\Model;

final readonly class Totals
{
    public function __construct(
        public int $incomes,
        public int $expenses,
    ) {
    }
}
