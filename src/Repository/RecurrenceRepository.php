<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Recurrence;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Recurrence>
 */
class RecurrenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Recurrence::class);
    }

    /**
     * @return list<Recurrence>
     */
    public function findAllOrderedByDay(): array
    {
        return $this->createQueryBuilder('r')
            ->orderBy('r.dayOfMonth')
            ->addOrderBy('r.label')
            ->join('r.category', 'c')
            ->addSelect('c')
            ->getQuery()->getResult();
    }
}
