<?php

declare(strict_types=1);

namespace App\Service\Goal;

use App\Enum\GoalScopeEnum;
use App\Model\GoalList;
use App\Repository\GoalRepository;

final readonly class GoalListService
{
    public function __construct(
        private GoalRepository $repository,
    ) {
    }

    public function list(): GoalList
    {
        $global = null;
        $categories = [];
        $savings = null;

        foreach ($this->repository->findAllOrderedByCategory() as $goal) {
            $type = $goal->getType();

            switch ($type) {
                case GoalScopeEnum::DEPENSE_GLOBALE:
                    $global = $goal;
                    break;
                case GoalScopeEnum::DEPENSE_CATEGORIE:
                    $categories[] = $goal;
                    break;
                case GoalScopeEnum::EPARGNE:
                    $savings = $goal;
                    break;
            }
        }

        return new GoalList($global, $categories, $savings);
    }
}
