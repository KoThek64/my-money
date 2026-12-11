<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Category;

final readonly class CategoryExpense
{
    public function __construct(
        public Category $category,
        public int $amount,
    ) {
    }
}
