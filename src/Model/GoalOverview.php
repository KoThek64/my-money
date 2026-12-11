<?php

declare(strict_types=1);

namespace App\Model;

final readonly class GoalOverview
{
    /**
     * @param list<GoalProgress> $categories
     */
    public function __construct(
        public ?GoalProgress $global,
        public array $categories,
        public ?SavingsGoalProgress $savings,
    ) {
    }
}
