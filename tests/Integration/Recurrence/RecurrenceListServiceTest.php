<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recurrence;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Model\ActiveRecurrence;
use App\Model\RecurrenceList;
use App\Service\Recurrence\RecurrenceListService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * F03 / RG-5 — liste des récurrences : revenus, dépenses, totaux mensuels, prochaine date, arrêtées à part.
 */
final class RecurrenceListServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private RecurrenceListService $service;

    private User $alice;

    private Category $rent;

    private Category $salary;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var RecurrenceListService $service */
        $service = self::getContainer()->get(RecurrenceListService::class);
        $this->service = $service;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->rent = $this->category('Loyer', MovementKindEnum::DEPENSE, $this->alice);
        $this->salary = $this->category('Salaire', MovementKindEnum::REVENU, $this->alice);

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

    private function category(string $name, MovementKindEnum $type, User $owner): Category
    {
        $category = new Category();
        $category->setName($name)
            ->setType($type)
            ->setColor('#000000')
            ->setIcon('tabler:tag')
            ->setUser($owner);
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function recurrence(
        string $label,
        ?Category $category = null,
        int $amount = 1000,
        int $dayOfMonth = 5,
        string $lastGeneratedMonth = '2026-09',
        bool $stopped = false,
    ): Recurrence {
        $category ??= $this->rent;

        $recurrence = new Recurrence()
            ->setUser($category->getUser())
            ->setCategory($category)
            ->setAmount($amount)
            ->setLabel($label)
            ->setDayOfMonth($dayOfMonth)
            ->setLastGeneratedMonth($lastGeneratedMonth);
        if ($stopped) {
            $recurrence->setStoppedAt(new \DateTimeImmutable('2026-09-01 10:00:00'));
        }
        $this->entityManager->persist($recurrence);
        $this->entityManager->flush();

        return $recurrence;
    }

    private function occurrence(Recurrence $recurrence, string $date): void
    {
        $this->entityManager->persist(new Transaction()
            ->setUser($recurrence->getUser())
            ->setCategory($recurrence->getCategory())
            ->setRecurrence($recurrence)
            ->setAmount($recurrence->getAmount())
            ->setLabel($recurrence->getLabel())
            ->setDate(new \DateTimeImmutable($date)));
        $this->entityManager->flush();
    }

    private function list(): RecurrenceList
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->list();
    }

    /**
     * @param list<ActiveRecurrence> $active
     *
     * @return list<string|null>
     */
    private static function labels(array $active): array
    {
        return array_map(static fn (ActiveRecurrence $item): ?string => $item->recurrence->getLabel(), $active);
    }

    /**
     * @param list<Recurrence> $stopped
     *
     * @return list<string|null>
     */
    private static function stoppedLabels(array $stopped): array
    {
        return array_map(static fn (Recurrence $recurrence): ?string => $recurrence->getLabel(), $stopped);
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function nextDates(): iterable
    {
        yield 'ce mois-ci' => [20, '2026-08', '2026-09-20'];
        yield 'le mois prochain' => [5, '2026-09', '2026-10-05'];
        yield 'le 31 dans un mois de 30 jours' => [31, '2026-08', '2026-09-30'];
        yield 'le 31 en février' => [31, '2027-01', '2027-02-28'];
        yield 'le 30 en février d\'une année bissextile' => [30, '2028-01', '2028-02-29'];
        yield 'changement d\'année' => [5, '2026-12', '2027-01-05'];
    }

    /**
     * RG-5 — le mois qui suit le dernier mois traité, rabattu sur son dernier jour si besoin.
     */
    #[DataProvider('nextDates')]
    public function testNextDateFollowsTheLastHandledMonth(int $dayOfMonth, string $lastGeneratedMonth, string $expected): void
    {
        $this->recurrence('Loyer', dayOfMonth: $dayOfMonth, lastGeneratedMonth: $lastGeneratedMonth);

        $expenses = $this->list()->expenses;

        self::assertCount(1, $expenses);
        self::assertSame($expected, $expenses[0]->nextDate->format('Y-m-d'));
    }

    public function testIncomesAndExpensesAreSeparatedWithTheirTotals(): void
    {
        $this->recurrence('Loyer', amount: 78000);
        $this->recurrence('Netflix', amount: 1599);
        $this->recurrence('Salaire', $this->salary, 230000);
        $this->recurrence('Prime', $this->salary, 5050);

        $list = $this->list();

        self::assertEqualsCanonicalizing(['Loyer', 'Netflix'], self::labels($list->expenses));
        self::assertEqualsCanonicalizing(['Salaire', 'Prime'], self::labels($list->incomes));
        self::assertSame(79599, $list->expensesTotal);
        self::assertSame(235050, $list->incomesTotal);
    }

    /**
     * RG-6 — une récurrence arrêtée est conservée, mais ne compte plus.
     */
    public function testStoppedRecurrencesAreApartAndOutOfTheTotals(): void
    {
        $this->recurrence('Loyer', amount: 78000);
        $this->recurrence('Salle de sport', amount: 3000, stopped: true);
        $this->recurrence('Salaire', $this->salary, 230000);
        $this->recurrence('Ancien salaire', $this->salary, 200000, stopped: true);

        $list = $this->list();

        self::assertSame(['Loyer'], self::labels($list->expenses));
        self::assertSame(['Salaire'], self::labels($list->incomes));
        self::assertEqualsCanonicalizing(['Salle de sport', 'Ancien salaire'], self::stoppedLabels($list->stopped));
        self::assertSame(78000, $list->expensesTotal);
        self::assertSame(230000, $list->incomesTotal);
    }

    public function testEachListIsSortedByDayThenLabel(): void
    {
        // Enregistrées dans le désordre ; le 10 doit suivre le 5 (tri numérique, pas alphabétique).
        foreach ([['Assurance', 10], ['Netflix', 5], ['Loyer', 5], ['Box', 10]] as [$label, $day]) {
            $this->recurrence($label, dayOfMonth: $day);
            $this->recurrence($label, $this->salary, dayOfMonth: $day);
            $this->recurrence($label, dayOfMonth: $day, stopped: true);
        }

        $list = $this->list();

        $expected = ['Loyer', 'Netflix', 'Assurance', 'Box'];
        self::assertSame($expected, self::labels($list->expenses));
        self::assertSame($expected, self::labels($list->incomes));
        self::assertSame($expected, self::stoppedLabels($list->stopped));
    }

    /**
     * RG-1 — ni affichées, ni comptées.
     */
    public function testOtherAccountsRecurrencesAreIgnored(): void
    {
        $bob = $this->user('bob@my-money.test');
        $bobsRent = $this->category('Loyer de Bob', MovementKindEnum::DEPENSE, $bob);
        $bobsSalary = $this->category('Salaire de Bob', MovementKindEnum::REVENU, $bob);
        $this->recurrence('Loyer', amount: 78000);
        $this->recurrence('Loyer de Bob', $bobsRent, 60000);
        $this->recurrence('Salaire de Bob', $bobsSalary, 190000);
        $this->recurrence('Ancien loyer de Bob', $bobsRent, 50000, stopped: true);

        $list = $this->list();

        self::assertSame(['Loyer'], self::labels($list->expenses));
        self::assertSame([], $list->incomes);
        self::assertSame([], $list->stopped);
        self::assertSame(78000, $list->expensesTotal);
        self::assertSame(0, $list->incomesTotal);
    }

    /**
     * RG-4 — une récurrence conserve sa catégorie archivée.
     */
    public function testRecurrenceOfAnArchivedCategoryIsStillListed(): void
    {
        $this->recurrence('Loyer', amount: 78000);
        $this->rent->setArchivedAt(new \DateTimeImmutable('2026-09-01 10:00:00'));
        $this->entityManager->flush();

        $list = $this->list();

        self::assertSame(['Loyer'], self::labels($list->expenses));
        self::assertSame(78000, $list->expensesTotal);
    }

    public function testWithoutRecurrenceEverythingIsEmpty(): void
    {
        $list = $this->list();

        self::assertSame([], $list->incomes);
        self::assertSame([], $list->expenses);
        self::assertSame([], $list->stopped);
        self::assertSame(0, $list->incomesTotal);
        self::assertSame(0, $list->expensesTotal);
    }

    /**
     * @return iterable<string, array{int, string, list<string>, bool}>
     */
    public static function badges(): iterable
    {
        yield 'occurrence générée ce mois-ci' => [5, '2026-09', ['2026-08-05', '2026-09-05'], true];
        yield 'jour pas encore atteint' => [20, '2026-08', ['2026-08-20'], false];
        // lastGeneratedMonth vaut le mois courant, mais rien n'a été généré : il ne prouve rien.
        yield 'créée après son jour' => [10, '2026-09', [], false];
        yield 'commande pas encore passée ce mois-ci' => [5, '2026-08', ['2026-08-05'], false];
    }

    /**
     * Choix 6 — badge GÉNÉRÉE : une occurrence de cette récurrence existe dans le mois courant.
     *
     * @param list<string> $occurrences
     */
    #[DataProvider('badges')]
    public function testGeneratedThisMonthReflectsAnExistingOccurrence(int $dayOfMonth, string $lastGeneratedMonth, array $occurrences, bool $expected): void
    {
        $recurrence = $this->recurrence('Loyer', dayOfMonth: $dayOfMonth, lastGeneratedMonth: $lastGeneratedMonth);
        foreach ($occurrences as $date) {
            $this->occurrence($recurrence, $date);
        }

        $expenses = $this->list()->expenses;

        self::assertCount(1, $expenses);
        self::assertSame($expected, $expenses[0]->generatedThisMonth);
    }

    public function testOccurrenceOfAnotherRecurrenceDoesNotCount(): void
    {
        $generated = $this->recurrence('Loyer', dayOfMonth: 5);
        $this->recurrence('Loyer', dayOfMonth: 5);
        $this->occurrence($generated, '2026-09-05');

        $badges = array_map(
            static fn (ActiveRecurrence $item): bool => $item->generatedThisMonth,
            $this->list()->expenses,
        );

        self::assertEqualsCanonicalizing([true, false], $badges);
    }

    /**
     * Une saisie manuelle n'a pas de récurrence : même libellé et même catégorie, elle ne compte pas.
     */
    public function testManualTransactionDoesNotCount(): void
    {
        $this->recurrence('Loyer', dayOfMonth: 5);
        $this->entityManager->persist(new Transaction()
            ->setUser($this->alice)
            ->setCategory($this->rent)
            ->setAmount(1000)
            ->setLabel('Loyer')
            ->setDate(new \DateTimeImmutable('2026-09-05')));
        $this->entityManager->flush();

        $expenses = $this->list()->expenses;

        self::assertCount(1, $expenses);
        self::assertFalse($expenses[0]->generatedThisMonth);
    }
}
