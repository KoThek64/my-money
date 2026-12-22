<?php

declare(strict_types=1);

namespace App\Model;

final readonly class CumulativeExpenses
{
    /**
     * @param list<int> $current
     * @param list<int> $previous
     */
    public function __construct(
        public \DateTimeImmutable $month,
        public array $current,
        public array $previous,
        public int $difference,
    ) {
    }
}
