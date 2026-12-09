<?php

declare(strict_types=1);

namespace App\Service\Goal;

use App\Entity\Goal;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CrudGoalService
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function create(Goal $goal): void
    {
        $this->em->persist($goal);
        $this->em->flush();
    }

    public function edit(): void
    {
        $this->em->flush();
    }

    public function delete(Goal $goal): void
    {
        $this->em->remove($goal);
        $this->em->flush();
    }
}
