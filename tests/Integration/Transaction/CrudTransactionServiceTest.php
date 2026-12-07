<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transaction;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Service\Recurrence\RecurrenceGeneratorService;
use App\Service\Transaction\CrudTransactionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * F03 — « répéter chaque mois » à la saisie : la transaction devient la 1ʳᵉ occurrence d'une récurrence.
 * RG-5 — ni rattrapage d'une date passée, ni doublon d'une date à venir.
 * RG-6 — supprimer une occurrence arrête sa récurrence ; l'historique reste.
 */
final class CrudTransactionServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private User $alice;

    private Category $rent;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-12-06 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = new User();
        $this->alice->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $this->rent = new Category();
        $this->rent->setName('Loyer')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:home')
            ->setUser($this->alice);
        $this->entityManager->persist($this->alice);
        $this->entityManager->persist($this->rent);
        $this->entityManager->flush();
    }

    private function service(): CrudTransactionService
    {
        /** @var CrudTransactionService $service */
        $service = self::getContainer()->get(CrudTransactionService::class);

        return $service;
    }

    private function create(string $date, bool $repeatMonthly = true): void
    {
        $this->service()->create(new Transaction()
            ->setUser($this->alice)
            ->setCategory($this->rent)
            ->setAmount(78000)
            ->setLabel('Loyer')
            ->setDate(new \DateTimeImmutable($date)), $repeatMonthly);
        $this->entityManager->clear();
    }

    /**
     * Lu en SQL : la valeur doit être enregistrée, pas seulement posée sur l'objet.
     *
     * @return list<array<string, mixed>>
     */
    private function recurrenceRows(): array
    {
        return $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, user_id, category_id, amount, label, day_of_month, last_generated_month, stopped_at FROM recurrence',
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function transactionRows(): array
    {
        return $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT date, recurrence_id FROM transaction ORDER BY date',
        );
    }

    private function recurrence(?string $stoppedAt = null): Recurrence
    {
        $recurrence = new Recurrence()
            ->setUser($this->alice)
            ->setCategory($this->rent)
            ->setAmount(78000)
            ->setLabel('Loyer')
            ->setDayOfMonth(6)
            ->setLastGeneratedMonth('2026-12')
            ->setStoppedAt(null === $stoppedAt ? null : new \DateTimeImmutable($stoppedAt));
        $this->entityManager->persist($recurrence);
        $this->entityManager->flush();

        return $recurrence;
    }

    private function transaction(string $date, ?Recurrence $recurrence = null): Uuid
    {
        $transaction = new Transaction()
            ->setUser($this->alice)
            ->setCategory($this->rent)
            ->setRecurrence($recurrence)
            ->setAmount(78000)
            ->setLabel('Loyer')
            ->setDate(new \DateTimeImmutable($date));
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        $id = $transaction->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * Comme le contrôleur : l'entité est relue depuis la base.
     */
    private function delete(Uuid $id): void
    {
        $this->entityManager->clear();
        $transaction = $this->entityManager->find(Transaction::class, $id);
        self::assertInstanceOf(Transaction::class, $transaction);

        $this->service()->delete($transaction);
        $this->entityManager->clear();
    }

    private function stoppedAt(Recurrence $recurrence): mixed
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT stopped_at FROM recurrence WHERE id = ?',
            [(string) $recurrence->getId()],
        );
    }

    /**
     * Aujourd'hui : le 06/12/2026. lastGeneratedMonth = max(mois de la transaction, dernier mois déjà traité).
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function startingMonths(): iterable
    {
        yield 'aujourd\'hui' => ['2026-12-06', 6, '2026-12'];
        yield 'plus tôt ce mois-ci' => ['2026-12-03', 3, '2026-12'];
        // Sans quoi le générateur recréerait la transaction du 20.
        yield 'plus tard ce mois-ci' => ['2026-12-20', 20, '2026-12'];
        yield 'mois futur' => ['2027-01-05', 5, '2027-01'];
        // Pas de rattrapage d'octobre ni de novembre : prochaine occurrence le 28/12.
        yield 'mois passé, jour pas encore atteint ce mois-ci' => ['2026-09-28', 28, '2026-11'];
        yield 'mois passé, jour déjà passé ce mois-ci' => ['2026-09-03', 3, '2026-12'];
    }

    #[DataProvider('startingMonths')]
    public function testRepeatedTransactionStartsTheRecurrenceAfterTheRightMonth(string $date, int $dayOfMonth, string $expected): void
    {
        $this->create($date);

        $rows = $this->recurrenceRows();
        self::assertCount(1, $rows);
        self::assertSame($dayOfMonth, $rows[0]['day_of_month']);
        self::assertSame($expected, $rows[0]['last_generated_month']);
    }

    public function testRecurrenceCopiesTheTransactionAndTheTransactionIsItsFirstOccurrence(): void
    {
        $this->create('2026-12-06');

        $rows = $this->recurrenceRows();
        self::assertCount(1, $rows);
        self::assertSame((string) $this->alice->getId(), $rows[0]['user_id']);
        self::assertSame((string) $this->rent->getId(), $rows[0]['category_id']);
        self::assertSame(78000, $rows[0]['amount']);
        self::assertSame('Loyer', $rows[0]['label']);
        self::assertNull($rows[0]['stopped_at']);
        self::assertSame([['date' => '2026-12-06', 'recurrence_id' => $rows[0]['id']]], $this->transactionRows());
    }

    public function testTransactionWithoutRepeatCreatesNoRecurrence(): void
    {
        $this->create('2026-12-06', repeatMonthly: false);

        self::assertSame([], $this->recurrenceRows());
        self::assertSame([['date' => '2026-12-06', 'recurrence_id' => null]], $this->transactionRows());
    }

    /**
     * De bout en bout : le jour saisi arrive, puis le mois suivant.
     */
    public function testGenerationNeitherDuplicatesTheSavedTransactionNorSkipsTheNextMonth(): void
    {
        $this->create('2026-12-20');
        /** @var RecurrenceGeneratorService $generator */
        $generator = self::getContainer()->get(RecurrenceGeneratorService::class);

        self::mockTime('2026-12-20 12:00:00');
        $generator->generate();
        $this->entityManager->clear();
        self::mockTime('2027-01-20 12:00:00');
        $generator->generate();

        self::assertSame(
            ['2026-12-20', '2027-01-20'],
            array_column($this->transactionRows(), 'date'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function occurrences(): iterable
    {
        yield 'occurrence du mois' => ['2026-12-06'];
        // La spec ne distingue pas : corriger une vieille occurrence arrête aussi la récurrence.
        yield 'ancienne occurrence' => ['2026-01-06'];
    }

    #[DataProvider('occurrences')]
    public function testDeletingAnOccurrenceStopsItsRecurrence(string $date): void
    {
        $recurrence = $this->recurrence();
        $id = $this->transaction($date, $recurrence);

        $this->delete($id);

        self::assertSame('2026-12-06 12:00:00', $this->stoppedAt($recurrence));
        self::assertSame('2026-12-06 12:00:00', $this->entityManager->getConnection()->fetchOne(
            'SELECT deleted_at FROM transaction WHERE id = ?',
            [(string) $id],
        ));
    }

    public function testDeletingAnOccurrenceOfAStoppedRecurrenceKeepsTheFirstStopDate(): void
    {
        $recurrence = $this->recurrence('2026-11-20 08:00:00');
        $id = $this->transaction('2026-11-06', $recurrence);

        $this->delete($id);

        self::assertSame('2026-11-20 08:00:00', $this->stoppedAt($recurrence));
    }

    public function testDeletingAnOccurrenceKeepsTheRecurrenceAndItsHistory(): void
    {
        $recurrence = $this->recurrence();
        $this->transaction('2026-10-06', $recurrence);
        $november = $this->transaction('2026-11-06', $recurrence);
        $this->transaction('2026-12-06', $recurrence);

        $this->delete($november);

        $recurrenceId = (string) $recurrence->getId();
        self::assertSame([$recurrenceId], array_column($this->recurrenceRows(), 'id'));
        self::assertSame(
            [
                ['date' => '2026-10-06', 'recurrence_id' => $recurrenceId, 'trashed' => false],
                ['date' => '2026-11-06', 'recurrence_id' => $recurrenceId, 'trashed' => true],
                ['date' => '2026-12-06', 'recurrence_id' => $recurrenceId, 'trashed' => false],
            ],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT date, recurrence_id, deleted_at IS NOT NULL AS trashed FROM transaction ORDER BY date',
            ),
        );
    }

    public function testDeletingASimpleTransactionStopsNoRecurrence(): void
    {
        $recurrence = $this->recurrence();
        $this->transaction('2026-12-06', $recurrence);
        $simple = $this->transaction('2026-12-05');

        $this->delete($simple);

        self::assertNull($this->stoppedAt($recurrence));
    }
}
