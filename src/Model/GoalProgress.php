<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Goal;
use App\Enum\GaugeLevelEnum;

final readonly class GoalProgress
{
    public function __construct(
        public Goal $goal,
        public int $spent,
        public int $remaining,
        public GaugeLevelEnum $level,
    ) {
    }
}
