<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Goal;

final readonly class GoalList
{
    /**
     * @param list<Goal> $categories
     */
    public function __construct(
        public ?Goal $global,
        public array $categories,
        public ?Goal $savings,
    ) {
    }
}
