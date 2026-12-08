<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Transaction;
use App\Enum\MovementKindEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Transaction>
 */
class TransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Transaction::class);
    }

    /**
     * @return list<Transaction>
     */
    private function fetchIncludingTrashed(QueryBuilder $qb): array
    {
        $filters = $this->getEntityManager()->getFilters();
        $filters->disable('soft_delete');

        try {
            return $qb->getQuery()->getResult();
        } finally {
            $filters->enable('soft_delete');
        }
    }

    /**
     * @return list<Transaction>
     */
    public function findBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, ?MovementKindEnum $type = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.date BETWEEN :from AND :to')
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->join('t.category', 'c');

        if ($type instanceof MovementKindEnum) {
            $qb->andWhere('c.type = :type')
                ->setParameter('type', $type);
        }

        $qb->orderBy('t.date', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC');

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Transaction>
     */
    public function findTrashedSince(\DateTimeImmutable $since): array
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.deletedAt >= :since')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->orderBy('t.deletedAt', 'DESC');

        return $this->fetchIncludingTrashed($qb);
    }

    public function findOneTrashedSince(Uuid $id, \DateTimeImmutable $since): ?Transaction
    {
        $qb = $this->createQueryBuilder('t')
            ->where('t.id = :id')
            ->andWhere('t.deletedAt >= :since')
            ->setParameter('id', $id, UuidType::NAME)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);

        return $this->fetchIncludingTrashed($qb)[0] ?? null;
    }

    public function deleteTrashedBefore(\DateTimeImmutable $limit): int
    {
        $qb = $this->createQueryBuilder('t')
            ->delete()
            ->where('t.deletedAt < :limit')
            ->setParameter('limit', $limit, Types::DATETIME_IMMUTABLE);

        $filters = $this->getEntityManager()->getFilters();
        $filters->disable('soft_delete');

        try {
            return $qb->getQuery()->execute();
        } finally {
            $filters->enable('soft_delete');
        }
    }

    /**
     * @return list<string>
     */
    public function findRecurrenceIdsWithOccurrenceBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $ids = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.recurrence)')
            ->distinct()
            ->where('t.date BETWEEN :from AND :to')
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->andWhere('t.recurrence IS NOT NULL')
            ->getQuery()->getSingleColumnResult();

        $toString = static fn (mixed $value): string => is_string($value) ? $value : throw new \LogicException();

        return array_values(array_map($toString, $ids));
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function findFirstDateUntil(\DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $result = $this->createQueryBuilder('t')
            ->select('MIN(t.date)')
            ->where('t.date <= :today')
            ->setParameter('today', $today, Types::DATE_IMMUTABLE)
            ->getQuery()->getSingleScalarResult();

        if (is_string($result)) {
            return new \DateTimeImmutable($result);
        }

        return null;
    }
}
