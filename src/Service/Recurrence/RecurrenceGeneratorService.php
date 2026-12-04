<?php

declare(strict_types=1);

namespace App\Service\Recurrence;

use App\Entity\Transaction;
use App\Repository\RecurrenceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

readonly class RecurrenceGeneratorService
{
    public function __construct(
        private RecurrenceRepository $recurrenceRepository,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private OccurrenceDateService $dateService,
    ) {
    }

    public function generate(): int
    {
        $today = $this->clock->now();
        $count = 0;

        foreach ($this->recurrenceRepository->findGeneratable() as $recurrence) {
            $lastMonth = $recurrence->getLastGeneratedMonth() ?? throw new \LogicException();
            $nextMonth = new \DateTimeImmutable($lastMonth.'-01')->modify('+1 month');
            $occurrenceDate = $this->dateService->occurrenceDateIn($recurrence, $nextMonth);

            while ($occurrenceDate <= $today) {
                $transaction = new Transaction()
                    ->setAmount($recurrence->getAmount())
                    ->setLabel($recurrence->getLabel())
                    ->setCategory($recurrence->getCategory())
                    ->setDate($occurrenceDate)
                    ->setUser($recurrence->getUser())
                    ->setRecurrence($recurrence);

                $this->em->persist($transaction);

                $recurrence->setLastGeneratedMonth($nextMonth->format('Y-m'));
                ++$count;

                $nextMonth = $nextMonth->modify('+1 month');
                $occurrenceDate = $this->dateService->occurrenceDateIn($recurrence, $nextMonth);
            }
        }

        $this->em->flush();

        return $count;
    }
}
