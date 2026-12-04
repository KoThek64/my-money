<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Recurrence;

final readonly class ActiveRecurrence
{
    public function __construct(
        public Recurrence $recurrence,
        public \DateTimeImmutable $nextDate,
        public bool $generatedThisMonth,
    ) {
    }
}
