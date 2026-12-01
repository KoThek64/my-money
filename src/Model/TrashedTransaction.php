<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Transaction;

final readonly class TrashedTransaction
{
    public function __construct(
        public Transaction $transaction,
        public int $daysAgo,
        public int $daysLeft,
    ) {
    }
}
