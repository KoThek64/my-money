<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Goal;

final readonly class SavingsGoalProgress
{
    public function __construct(
        public Goal $goal,
        public int $saved,
        public bool $reached,
    ) {
    }
}
