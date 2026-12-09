<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Category;
use App\Entity\Goal;
use App\Enum\GoalScopeEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Goal>
 */
class GoalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Goal::class);
    }

    public function existsForScope(GoalScopeEnum $type, ?Category $category): bool
    {
        $qb = $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('g.type = :type')
            ->setParameter('type', $type);

        if ($category instanceof Category) {
            $qb->andWhere('g.category = :category')
                ->setParameter('category', $category);
        } else {
            $qb->andWhere('g.category IS NULL');
        }

        return ((int) $qb->getQuery()->getSingleScalarResult()) > 0;
    }

    /**
     * @return list<Goal>
     */
    public function findAllOrderedByCategory(): array
    {
        return $this->createQueryBuilder('g')
            ->leftJoin('g.category', 'c')
            ->addSelect('c')
            ->orderBy('c.name')
            ->getQuery()->getResult();
    }
}
