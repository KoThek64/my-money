<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transaction;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Model\TrashedTransaction;
use App\Service\Transaction\TransactionHistoryService;
use App\Service\Transaction\TrashService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * RG-7 — corbeille : liste, restauration et purge au-delà de 30 jours calendaires.
 * RG-6b — restaurer une occurrence peut réactiver sa récurrence, sur demande seulement.
 */
final class TrashServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private TrashService $service;

    private User $alice;

    private User $bob;

    private Category $groceries;

    private Category $bobsGroceries;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var TrashService $service */
        $service = self::getContainer()->get(TrashService::class);
        $this->service = $service;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->bob = $this->user('bob@my-money.test');
        $this->groceries = $this->category($this->alice);
        $this->bobsGroceries = $this->category($this->bob);

        // Comme OwnerFilterListener à chaque requête : seules les données d'Alice sont visibles.
        $this->entityManager->getFilters()
            ->enable(OwnerFilter::NAME)
            ->setParameter(OwnerFilter::PARAMETER, $this->alice->getId(), UuidType::NAME);
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email)->setPassword('irrelevant');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function category(User $owner): Category
    {
        $category = new Category();
        $category->setName('Courses')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:cart')
            ->setUser($owner);
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function transaction(string $label, ?string $deletedAt = null, ?Category $category = null, string $date = '2026-09-10', int $amount = 1000): Uuid
    {
        $category ??= $this->groceries;

        $transaction = new Transaction()
            ->setUser($category->getUser())
            ->setCategory($category)
            ->setAmount($amount)
            ->setLabel($label)
            ->setDate(new \DateTimeImmutable($date));
        if (null !== $deletedAt) {
            $transaction->setDeletedAt(new \DateTimeImmutable($deletedAt));
        }
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        $id = $transaction->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * Occurrence supprimée le 12/09, ce qui a arrêté sa récurrence.
     */
    private function trashedOccurrence(int $dayOfMonth, string $lastGeneratedMonth, ?string $stoppedAt = '2026-09-12 10:00:00', string $date = '2026-09-10'): Recurrence
    {
        $recurrence = new Recurrence()
            ->setUser($this->alice)
            ->setCategory($this->groceries)
            ->setAmount(1000)
            ->setLabel('Abonnement')
            ->setDayOfMonth($dayOfMonth)
            ->setLastGeneratedMonth($lastGeneratedMonth)
            ->setStoppedAt(null === $stoppedAt ? null : new \DateTimeImmutable($stoppedAt));
        $this->entityManager->persist($recurrence);
        $this->entityManager->persist(new Transaction()
            ->setUser($this->alice)
            ->setCategory($this->groceries)
            ->setRecurrence($recurrence)
            ->setAmount(1000)
            ->setLabel('Abonnement')
            ->setDate(new \DateTimeImmutable($date))
            ->setDeletedAt(new \DateTimeImmutable('2026-09-12 10:00:00')));
        $this->entityManager->flush();

        return $recurrence;
    }

    /**
     * Comme le contrôleur : l'occurrence est relue depuis la corbeille.
     */
    private function restoreTheOnlyTrashed(?bool $reactivate): void
    {
        $this->entityManager->clear();
        $trash = $this->service->list();
        self::assertCount(1, $trash);
        $id = $trash[0]->transaction->getId();
        self::assertInstanceOf(Uuid::class, $id);
        $this->entityManager->clear();
        $transaction = $this->service->findTrashed($id);
        self::assertInstanceOf(Transaction::class, $transaction);

        if (null === $reactivate) {
            $this->service->restore($transaction);
        } else {
            $this->service->restore($transaction, $reactivate);
        }
        $this->entityManager->clear();
    }

    /**
     * @return array{last_generated_month: string|null, stopped_at: string|null}
     */
    private function recurrenceRow(Recurrence $recurrence): array
    {
        /** @var array{last_generated_month: string|null, stopped_at: string|null} $row */
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT last_generated_month, stopped_at FROM recurrence WHERE id = ?',
            [(string) $recurrence->getId()],
        );

        return $row;
    }

    private function trashedCount(): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM transaction WHERE deleted_at IS NOT NULL',
        );
    }

    /**
     * @return list<TrashedTransaction>
     */
    private function list(): array
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->list();
    }

    /**
     * @param list<TrashedTransaction> $trash
     *
     * @return list<string|null>
     */
    private static function labels(array $trash): array
    {
        return array_map(static fn (TrashedTransaction $item): ?string => $item->transaction->getLabel(), $trash);
    }

    /**
     * Lu en SQL : ni le filtre de corbeille ni celui du propriétaire ne s'y appliquent.
     */
    private function exists(Uuid $id): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM transaction WHERE id = ?',
            [(string) $id],
        );
    }

    /**
     * En ligne de commande, aucun utilisateur : le filtre du propriétaire n'est pas armé.
     */
    private function purgeAsCommand(): int
    {
        $this->entityManager->getFilters()->disable(OwnerFilter::NAME);
        $this->entityManager->clear();

        return $this->service->purge();
    }

    public function testListShowsTrashedTransactionsOnly(): void
    {
        $this->transaction('Boulangerie');
        $this->transaction('Carrefour', '2026-09-14 10:00:00');

        self::assertSame(['Carrefour'], self::labels($this->list()));
    }

    public function testListHidesOtherAccountsTrash(): void
    {
        $this->transaction('Carrefour', '2026-09-14 10:00:00');
        $this->transaction('Courses de Bob', '2026-09-14 10:00:00', $this->bobsGroceries);

        self::assertSame(['Carrefour'], self::labels($this->list()));
    }

    public function testLastDeletedComesFirst(): void
    {
        $this->transaction('Supprimée lundi', '2026-09-14 10:00:00', date: '2026-09-12');
        $this->transaction('Supprimée la semaine dernière', '2026-09-08 10:00:00', date: '2026-09-13');
        $this->transaction('Supprimée ce matin', '2026-09-15 08:00:00', date: '2026-09-01');

        self::assertSame(
            ['Supprimée ce matin', 'Supprimée lundi', 'Supprimée la semaine dernière'],
            self::labels($this->list()),
        );
    }

    /**
     * Jours calendaires, à partir du 15/09 à midi : l'heure de suppression ne compte pas.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function countdowns(): iterable
    {
        yield 'supprimée ce matin' => ['2026-09-15 08:00:00', 0, 30];
        yield 'supprimée la veille à 23 h 59' => ['2026-09-14 23:59:00', 1, 29];
        yield 'supprimée il y a 3 jours, en soirée' => ['2026-09-12 18:00:00', 3, 27];
        yield 'dernier jour avant la purge' => ['2026-08-16 09:00:00', 30, 0];
    }

    #[DataProvider('countdowns')]
    public function testCountdownIsInCalendarDays(string $deletedAt, int $daysAgo, int $daysLeft): void
    {
        $this->transaction('Carrefour', $deletedAt);

        $trash = $this->list();

        self::assertCount(1, $trash);
        self::assertSame($daysAgo, $trash[0]->daysAgo, 'Jours depuis la suppression.');
        self::assertSame($daysLeft, $trash[0]->daysLeft, 'Jours avant la purge.');
    }

    /**
     * Même si la purge a du retard : le 16/08 est le dernier jour récupérable.
     */
    public function testListHidesExpiredTransactionsEvenBeforeThePurge(): void
    {
        $this->transaction('Supprimée le 15/08 à 23 h 59', '2026-08-15 23:59:00');
        $this->transaction('Supprimée le 16/08 à minuit', '2026-08-16 00:00:00');

        self::assertSame(['Supprimée le 16/08 à minuit'], self::labels($this->list()));
    }

    public function testListKeepsTheDeletionTime(): void
    {
        $id = $this->transaction('Carrefour', '2026-09-14 10:00:00');

        $trash = $this->list();
        self::assertCount(1, $trash);
        $this->entityManager->flush();

        self::assertSame('2026-09-14 10:00:00', $this->entityManager->getConnection()->fetchOne(
            'SELECT deleted_at FROM transaction WHERE id = ?',
            [(string) $id],
        ));
    }

    public function testListLeavesTheTrashHiddenEverywhereElse(): void
    {
        $id = $this->transaction('Carrefour', '2026-09-14 10:00:00');

        $this->list();
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Transaction::class, $id));
    }

    public function testFindTrashedReturnsTheTransactionUntilTheLastDay(): void
    {
        $id = $this->transaction('Carrefour', '2026-08-16 00:00:00');
        $this->entityManager->clear();

        self::assertSame('Carrefour', $this->service->findTrashed($id)?->getLabel());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notInTheTrash(): iterable
    {
        yield 'transaction active' => ['active'];
        yield 'corbeille de Bob' => ['bob'];
        yield 'expirée, pas encore purgée' => ['expired'];
        yield 'identifiant inconnu' => ['unknown'];
    }

    #[DataProvider('notInTheTrash')]
    public function testFindTrashedIgnoresWhatIsNotInTheTrash(string $case): void
    {
        // Toujours une transaction récupérable : elle ne doit pas être renvoyée à la place.
        $this->transaction('Pharmacie', '2026-09-14 10:00:00');

        $id = match ($case) {
            'active' => $this->transaction('Boulangerie'),
            'bob' => $this->transaction('Courses de Bob', '2026-09-14 10:00:00', $this->bobsGroceries),
            'expired' => $this->transaction('Carrefour', '2026-08-15 23:59:00'),
            default => Uuid::v7(),
        };
        $this->entityManager->clear();

        self::assertNull($this->service->findTrashed($id));
    }

    public function testFindTrashedLeavesTheTrashHiddenEverywhereElse(): void
    {
        $id = $this->transaction('Carrefour', '2026-09-14 10:00:00');
        $this->entityManager->clear();

        self::assertInstanceOf(Transaction::class, $this->service->findTrashed($id));
        $this->entityManager->clear();

        self::assertNull($this->entityManager->find(Transaction::class, $id));
    }

    public function testRestoredTransactionCountsAgainInTheMonth(): void
    {
        $id = $this->transaction('Carrefour', '2026-09-14 10:00:00', amount: 1250);
        $this->entityManager->clear();

        $transaction = $this->service->findTrashed($id);
        self::assertInstanceOf(Transaction::class, $transaction);
        $this->service->restore($transaction);
        $this->entityManager->clear();

        /** @var TransactionHistoryService $history */
        $history = self::getContainer()->get(TransactionHistoryService::class);
        self::assertSame(1250, $history->month(2026, 9)->expenses);
        self::assertSame([], $this->list());
    }

    /**
     * Purgée à partir du 31ᵉ jour calendaire : le 16/08 est le dernier jour récupérable.
     */
    public function testPurgeDeletesAfterThirtyDaysOnly(): void
    {
        $expired = $this->transaction('Supprimée le 15/08 à 23 h 59', '2026-08-15 23:59:00');
        $lastDay = $this->transaction('Supprimée le 16/08 à minuit', '2026-08-16 00:00:00');

        $this->purgeAsCommand();

        self::assertFalse($this->exists($expired), 'Supprimée il y a 31 jours : doit être purgée.');
        self::assertTrue($this->exists($lastDay), 'Supprimée il y a 30 jours : encore récupérable.');
    }

    public function testPurgeKeepsActiveTransactionsWhateverTheirDate(): void
    {
        $old = $this->transaction('Loyer 2024', date: '2024-01-05');

        $this->purgeAsCommand();

        self::assertTrue($this->exists($old));
    }

    public function testPurgeEmptiesEveryAccountsTrashAndCountsWhatItDeleted(): void
    {
        $alices = $this->transaction('Carrefour', '2026-08-01 10:00:00');
        $bobs = $this->transaction('Courses de Bob', '2026-08-01 10:00:00', $this->bobsGroceries);
        $this->transaction('Boulangerie', '2026-09-14 10:00:00');

        self::assertSame(2, $this->purgeAsCommand());
        self::assertFalse($this->exists($alices));
        self::assertFalse($this->exists($bobs));
    }

    public function testPurgeLeavesTheTrashHiddenEverywhereElse(): void
    {
        $id = $this->transaction('Carrefour', '2026-09-14 10:00:00');

        $this->purgeAsCommand();

        self::assertTrue($this->exists($id));
        self::assertNull($this->entityManager->find(Transaction::class, $id));
    }

    public function testRestoreWithReactivationRestartsTheRecurrence(): void
    {
        $recurrence = $this->trashedOccurrence(10, '2026-09');

        $this->restoreTheOnlyTrashed(true);

        self::assertSame(0, $this->trashedCount());
        self::assertNull($this->recurrenceRow($recurrence)['stopped_at']);
    }

    /**
     * @return iterable<string, array{bool|null}>
     */
    public static function withoutReactivation(): iterable
    {
        yield 'paramètre omis' => [null];
        yield 'false explicite' => [false];
    }

    #[DataProvider('withoutReactivation')]
    public function testRestoreWithoutReactivationLeavesTheRecurrenceStopped(?bool $reactivate): void
    {
        $recurrence = $this->trashedOccurrence(10, '2026-09');

        $this->restoreTheOnlyTrashed($reactivate);

        self::assertSame(0, $this->trashedCount());
        self::assertSame(
            ['last_generated_month' => '2026-09', 'stopped_at' => '2026-09-12 10:00:00'],
            $this->recurrenceRow($recurrence),
        );
    }

    /**
     * Mêmes règles que la réactivation depuis Gestion › Récurrences (RG-5).
     *
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function reactivations(): iterable
    {
        // Le 10/10 est passé pendant l'arrêt : pas de rattrapage d'octobre.
        yield 'restaurée le mois suivant, jour passé' => ['2026-10-11 12:00:00', 10, '2026-09-10', '2026-10'];
        // L'occurrence du 20/09, saisie d'avance, existe : septembre ne doit pas être régénéré.
        yield 'restaurée le même mois, jour pas encore atteint' => ['2026-09-15 12:00:00', 20, '2026-09-20', '2026-09'];
    }

    #[DataProvider('reactivations')]
    public function testReactivationOnRestoreNeitherCatchesUpNorDuplicates(string $now, int $dayOfMonth, string $date, string $expected): void
    {
        $recurrence = $this->trashedOccurrence($dayOfMonth, '2026-09', date: $date);
        self::mockTime($now);

        $this->restoreTheOnlyTrashed(true);

        self::assertSame(['last_generated_month' => $expected, 'stopped_at' => null], $this->recurrenceRow($recurrence));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function nothingToReactivate(): iterable
    {
        yield 'transaction sans récurrence' => [false];
        yield 'récurrence déjà active' => [true];
    }

    #[DataProvider('nothingToReactivate')]
    public function testReactivationIsIgnoredWhenThereIsNothingToReactivate(bool $withActiveRecurrence): void
    {
        $recurrence = null;
        if ($withActiveRecurrence) {
            $recurrence = $this->trashedOccurrence(20, '2026-09', stoppedAt: null, date: '2026-09-20');
        } else {
            $this->transaction('Carrefour', '2026-09-12 10:00:00');
        }

        $this->restoreTheOnlyTrashed(true);

        self::assertSame(0, $this->trashedCount());
        if ($recurrence instanceof Recurrence) {
            self::assertSame(['last_generated_month' => '2026-09', 'stopped_at' => null], $this->recurrenceRow($recurrence));
        }
    }
}
