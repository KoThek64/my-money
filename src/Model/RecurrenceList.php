<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Recurrence;

final readonly class RecurrenceList
{
    /**
     * @param list<ActiveRecurrence> $incomes
     * @param list<ActiveRecurrence> $expenses
     * @param list<Recurrence>       $stopped
     */
    public function __construct(
        public array $incomes,
        public array $expenses,
        public int $incomesTotal,
        public int $expensesTotal,
        public array $stopped,
    ) {
    }
}
