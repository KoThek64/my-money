<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stats;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Model\CategoryExpense;
use App\Model\CumulativeExpenses;
use App\Model\MonthlyTotals;
use App\Model\Totals;
use App\Service\Stats\StatsService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * F05 — camembert : dépenses du mois par catégorie, de la plus grosse à la plus petite.
 * F05 / F06 / RG-9 — barres entrées/dépenses par mois et moyennes de référence hors mois en cours.
 * F06 / RG-9 — dépenses cumulées jour par jour, mois en cours contre mois précédent.
 */
final class StatsServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private StatsService $service;

    private User $alice;

    private Category $groceries;

    private Category $restaurant;

    private Category $salary;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var StatsService $service */
        $service = self::getContainer()->get(StatsService::class);
        $this->service = $service;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->groceries = $this->category('Courses');
        $this->restaurant = $this->category('Restaurant');
        $this->salary = $this->category('Salaire', MovementKindEnum::REVENU);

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

    private function category(
        string $name,
        MovementKindEnum $type = MovementKindEnum::DEPENSE,
        ?User $owner = null,
        bool $archived = false,
    ): Category {
        $category = new Category();
        $category->setName($name)
            ->setType($type)
            ->setColor('#000000')
            ->setIcon('tabler:tag')
            ->setUser($owner ?? $this->alice);
        if ($archived) {
            $category->setArchivedAt(new \DateTimeImmutable('2026-09-01 10:00:00'));
        }
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function transaction(string $date, int $amount, ?Category $category = null, bool $trashed = false): void
    {
        $category ??= $this->groceries;

        // Le service relit la base après un clear() : on repart de références.
        $categoryRef = $this->entityManager->getReference(Category::class, $category->getId());
        $userRef = $this->entityManager->getReference(User::class, $category->getUser()?->getId());

        $transaction = new Transaction()
            ->setUser($userRef)
            ->setCategory($categoryRef)
            ->setAmount($amount)
            ->setLabel('Transaction')
            ->setDate(new \DateTimeImmutable($date));
        if ($trashed) {
            $transaction->setDeletedAt(new \DateTimeImmutable('2026-09-14'));
        }
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();
    }

    /**
     * @return list<CategoryExpense>
     */
    private function expenses(int $year = 2026, int $month = 9): array
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->expensesByCategory($year, $month);
    }

    /**
     * Les parts du camembert, dans l'ordre : nom de catégorie => montant.
     *
     * @return array<string, int>
     */
    private function slices(int $year = 2026, int $month = 9): array
    {
        $slices = [];
        foreach ($this->expenses($year, $month) as $expense) {
            $slices[(string) $expense->category->getName()] = $expense->amount;
        }

        return $slices;
    }

    private function income(string $date, int $amount): void
    {
        $this->transaction($date, $amount, $this->salary);
    }

    /**
     * Les barres de l'année, dans l'ordre : 'Y-m' => [entrées, dépenses].
     *
     * @return array<string, array{int, int}>
     */
    private function bars(int $year = 2026): array
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        $bars = [];
        foreach ($this->service->monthly($year) as $month) {
            self::assertInstanceOf(MonthlyTotals::class, $month);
            $bars[$month->month->format('Y-m')] = [$month->incomes, $month->expenses];
        }

        return $bars;
    }

    /**
     * Les 12 barres d'une année vide, à compléter par chaque test.
     *
     * @return array<string, array{int, int}>
     */
    private function emptyYear(int $year): array
    {
        $bars = [];
        for ($month = 1; $month <= 12; ++$month) {
            $bars[\sprintf('%d-%02d', $year, $month)] = [0, 0];
        }

        return $bars;
    }

    private function average(?int $months = null): ?Totals
    {
        $this->entityManager->clear();

        return $this->service->average($months);
    }

    /**
     * @return array{int, int} [entrées, dépenses]
     */
    private function averageOf(?int $months = null): array
    {
        $average = $this->average($months);
        self::assertInstanceOf(Totals::class, $average);

        return [$average->incomes, $average->expenses];
    }

    private function cumulative(): CumulativeExpenses
    {
        $this->entityManager->clear();

        return $this->service->cumulativeExpenses();
    }

    /**
     * @return list<int>
     */
    private function repeat(int $value, int $days): array
    {
        return array_values(array_fill(0, $days, $value));
    }

    public function testMonthWithoutExpenseGivesAnEmptyList(): void
    {
        self::assertSame([], $this->expenses());
    }

    public function testExpensesAreAddedUpPerCategory(): void
    {
        $this->transaction('2026-09-03', 3000);
        $this->transaction('2026-09-10', 2000);
        $this->transaction('2026-09-05', 4000, $this->restaurant);

        $expenses = $this->expenses();

        self::assertCount(2, $expenses);
        self::assertSame($this->groceries->getId()?->toRfc4122(), $expenses[0]->category->getId()?->toRfc4122());
        self::assertSame('Courses', $expenses[0]->category->getName());
        self::assertSame(5000, $expenses[0]->amount);
        self::assertSame('Restaurant', $expenses[1]->category->getName());
        self::assertSame(4000, $expenses[1]->amount);
    }

    /**
     * Choix A — le camembert ne montre que les dépenses.
     */
    public function testIncomesAreLeftOut(): void
    {
        $this->transaction('2026-09-05', 230000, $this->salary);
        $this->transaction('2026-09-05', 1000);

        self::assertSame(['Courses' => 1000], $this->slices());
    }

    public function testOnlyTheRequestedMonthCounts(): void
    {
        $this->transaction('2026-07-31', 1);
        $this->transaction('2026-08-01', 10);
        $this->transaction('2026-08-31', 100);
        $this->transaction('2026-09-01', 1000);

        self::assertSame(['Courses' => 110], $this->slices(2026, 8));
    }

    /**
     * RG-3b — une dépense compte à partir de sa date, aujourd'hui compris.
     */
    public function testTodayCountsButNotTheFuture(): void
    {
        $this->transaction('2026-09-15', 1000);
        $this->transaction('2026-09-20', 2000);

        self::assertSame(['Courses' => 1000], $this->slices());
    }

    /**
     * RG-3b — un mois à venir n'a encore rien dépensé.
     */
    public function testFutureMonthIsEmpty(): void
    {
        $this->transaction('2026-10-05', 5000);

        self::assertSame([], $this->expenses(2026, 10));
    }

    public function testPastMonthIsComputed(): void
    {
        $this->transaction('2026-08-12', 2500);
        $this->transaction('2026-09-05', 1000);

        self::assertSame(['Courses' => 2500], $this->slices(2026, 8));
    }

    /**
     * RG-7 — la corbeille est exclue des calculs.
     */
    public function testTrashedExpensesDoNotCount(): void
    {
        $this->transaction('2026-09-05', 1000);
        $this->transaction('2026-09-10', 5000, trashed: true);

        self::assertSame(['Courses' => 1000], $this->slices());
    }

    /**
     * Choix B — pas de part à 0 € : une catégorie sans dépense comptée n'apparaît pas.
     */
    public function testCategoryWithNothingLeftToCountIsLeftOut(): void
    {
        $this->transaction('2026-09-05', 1000);
        $this->transaction('2026-09-05', 4000, $this->restaurant, trashed: true);
        $this->transaction('2026-09-20', 3000, $this->category('Loisirs'));

        self::assertSame(['Courses' => 1000], $this->slices());
    }

    /**
     * Choix C — une catégorie archivée a bien reçu cet argent.
     */
    public function testArchivedCategoryIsIncluded(): void
    {
        $this->transaction('2026-09-05', 4500, $this->category('Salle de sport', archived: true));

        self::assertSame(['Salle de sport' => 4500], $this->slices());
    }

    /**
     * Choix D — de la plus grosse dépense à la plus petite.
     */
    public function testCategoriesAreSortedByAmountDescending(): void
    {
        $this->transaction('2026-09-01', 9000, $this->restaurant);
        $this->transaction('2026-09-02', 3000);
        $this->transaction('2026-09-03', 5000, $this->category('Loisirs'));

        self::assertSame(['Restaurant' => 9000, 'Loisirs' => 5000, 'Courses' => 3000], $this->slices());
    }

    /**
     * Choix D — à montant égal, par nom.
     */
    public function testEqualAmountsAreSortedByName(): void
    {
        $this->transaction('2026-09-01', 4000);
        $this->transaction('2026-09-02', 4000, $this->category('Loisirs'));
        $this->transaction('2026-09-03', 4000, $this->restaurant);

        self::assertSame(['Courses' => 4000, 'Loisirs' => 4000, 'Restaurant' => 4000], $this->slices());
    }

    /**
     * RG-1 — les dépenses de Bob n'apparaissent pas chez Alice.
     */
    public function testOtherAccountsExpensesDoNotCount(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->transaction('2026-09-05', 1000);
        $this->transaction('2026-09-05', 50000, $this->category('Courses de Bob', owner: $bob));

        self::assertSame(['Courses' => 1000], $this->slices());
    }

    /**
     * Choix A — toujours 12 mois, de janvier à décembre, même sans transaction.
     */
    public function testMonthlyAlwaysGivesTwelveMonths(): void
    {
        self::assertSame($this->emptyYear(2026), $this->bars());
    }

    /**
     * Choix B — entrées et dépenses de chaque mois.
     */
    public function testMonthlyAddsUpIncomesAndExpensesPerMonth(): void
    {
        $this->income('2026-03-01', 200000);
        $this->transaction('2026-03-05', 30000);
        $this->transaction('2026-03-20', 20000, $this->restaurant);
        $this->transaction('2026-06-10', 4500);

        $expected = $this->emptyYear(2026);
        $expected['2026-03'] = [200000, 50000];
        $expected['2026-06'] = [0, 4500];

        self::assertSame($expected, $this->bars());
    }

    public function testMonthlyRespectsMonthAndYearBounds(): void
    {
        $this->transaction('2024-12-31', 1);
        $this->transaction('2025-01-31', 10);
        $this->transaction('2025-02-01', 100);
        $this->transaction('2026-01-01', 1000);

        $expected = $this->emptyYear(2025);
        $expected['2025-01'] = [0, 10];
        $expected['2025-02'] = [0, 100];

        self::assertSame($expected, $this->bars(2025));
    }

    /**
     * RG-3b — une transaction compte à partir de sa date.
     */
    public function testMonthlyFutureCountsNothingYet(): void
    {
        $this->transaction('2026-09-15', 1000);
        $this->transaction('2026-09-20', 2000);
        $this->transaction('2026-11-05', 5000);

        $expected = $this->emptyYear(2026);
        $expected['2026-09'] = [0, 1000];

        self::assertSame($expected, $this->bars());
    }

    /**
     * RG-7 — la corbeille est exclue des calculs.
     */
    public function testMonthlyIgnoresTrash(): void
    {
        $this->transaction('2026-05-05', 1000);
        $this->transaction('2026-05-10', 5000, trashed: true);

        $expected = $this->emptyYear(2026);
        $expected['2026-05'] = [0, 1000];

        self::assertSame($expected, $this->bars());
    }

    /**
     * RG-1 — les transactions de Bob n'apparaissent pas chez Alice.
     */
    public function testMonthlyIgnoresOtherAccounts(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->transaction('2026-05-05', 1000);
        $this->transaction('2026-05-05', 50000, $this->category('Courses de Bob', owner: $bob));

        $expected = $this->emptyYear(2026);
        $expected['2026-05'] = [0, 1000];

        self::assertSame($expected, $this->bars());
    }

    /**
     * Choix F — sans historique, pas de moyenne.
     */
    public function testAverageIsNullWithoutAnyTransaction(): void
    {
        self::assertNull($this->average());
        self::assertNull($this->average(5));
    }

    /**
     * Choix F / RG-9 — le mois en cours ne suffit pas : aucun mois complet.
     */
    public function testAverageIsNullWithOnlyTheCurrentMonth(): void
    {
        $this->transaction('2026-09-01', 1000);
        $this->income('2026-09-02', 200000);

        self::assertNull($this->average());
        self::assertNull($this->average(5));
    }

    /**
     * RG-9 — le mois en cours, incomplet, fausserait la référence.
     */
    public function testAverageLeavesTheCurrentMonthOut(): void
    {
        $this->transaction('2026-08-10', 1000);
        $this->transaction('2026-09-01', 50000);

        self::assertSame([0, 1000], $this->averageOf());
        self::assertSame([0, 1000], $this->averageOf(5));
    }

    /**
     * Choix D — de la première transaction au mois dernier ; un mois vide compte pour 0.
     */
    public function testAverageOfAllMonthsStartsAtTheFirstTransaction(): void
    {
        $this->transaction('2026-01-10', 60000);
        $this->transaction('2026-03-10', 20000);

        // Janvier → août : 8 mois, 80 000 / 8.
        self::assertSame([0, 10000], $this->averageOf());
    }

    /**
     * Choix E — les 5 mois qui précèdent le mois en cours.
     */
    public function testAverageOfLastFiveMonths(): void
    {
        $this->transaction('2026-03-10', 1000000);
        foreach (['04', '05', '06', '07', '08'] as $month) {
            $this->transaction("2026-$month-10", 10000);
        }

        self::assertSame([0, 10000], $this->averageOf(5));
        // Mars → août : 6 mois, 1 050 000 / 6.
        self::assertSame([0, 175000], $this->averageOf());
    }

    /**
     * Choix E — historique plus court que 5 mois : on ne divise que par les mois existants.
     */
    public function testLastFiveMonthsWithAShorterHistory(): void
    {
        $this->transaction('2026-07-10', 30000);
        $this->transaction('2026-08-10', 10000);

        self::assertSame([0, 20000], $this->averageOf(5));
    }

    public function testLastFiveMonthsCrossTheYear(): void
    {
        $this->transaction('2026-08-10', 99900);
        foreach (['2026-09', '2026-10', '2026-11', '2026-12', '2027-01'] as $month) {
            $this->transaction("$month-10", 10000);
        }
        $this->transaction('2027-02-05', 50000);

        self::mockTime('2027-02-10 12:00:00');

        self::assertSame([0, 10000], $this->averageOf(5));
    }

    /**
     * Choix C — les entrées ont aussi leur moyenne.
     */
    public function testAverageCoversIncomesAndExpenses(): void
    {
        $this->income('2026-07-01', 200000);
        $this->income('2026-08-01', 100000);
        $this->transaction('2026-08-10', 5000);

        self::assertSame([150000, 2500], $this->averageOf());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function roundingCases(): iterable
    {
        yield '33,33 c → 33 c' => [100, 33];
        yield '66,67 c → 67 c' => [200, 67];
    }

    /**
     * Choix G — centimes entiers, arrondis au plus proche.
     */
    #[DataProvider('roundingCases')]
    public function testAverageIsRoundedToTheNearestCent(int $spent, int $expected): void
    {
        // Juin → août : 3 mois.
        $this->transaction('2026-06-10', $spent);

        self::assertSame([0, $expected], $this->averageOf());
    }

    /**
     * RG-3b — une transaction à venir ne fait pas commencer l'historique.
     */
    public function testFutureTransactionsDoNotStartTheHistory(): void
    {
        $this->transaction('2026-10-05', 1000);

        self::assertNull($this->average());
        self::assertNull($this->average(5));
    }

    /**
     * RG-7 — une transaction en corbeille ne fait pas commencer l'historique.
     */
    public function testTrashDoesNotStartTheHistory(): void
    {
        $this->transaction('2026-01-10', 50000, trashed: true);
        $this->transaction('2026-08-10', 1000);

        self::assertSame([0, 1000], $this->averageOf());
    }

    /**
     * RG-1 — l'historique de Bob ne rallonge pas celui d'Alice.
     */
    public function testOtherAccountsDoNotStartTheHistory(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->transaction('2026-01-10', 50000, $this->category('Courses de Bob', owner: $bob));
        $this->transaction('2026-08-10', 1000);

        self::assertSame([0, 1000], $this->averageOf());
    }

    /**
     * Choix C / E / H — sans dépense : deux courbes plates à 0, aujourd'hui inclus.
     */
    public function testCumulativeWithoutExpenseIsFlatAtZero(): void
    {
        $cumulative = $this->cumulative();

        self::assertSame('2026-09-01', $cumulative->month->format('Y-m-d'));
        self::assertSame($this->repeat(0, 15), $cumulative->current);
        self::assertSame($this->repeat(0, 31), $cumulative->previous);
        self::assertSame(0, $cumulative->difference);
    }

    /**
     * Choix B / E — un jour sans dépense garde le cumul de la veille ; mois précédent vide = 0.
     */
    public function testCumulativeAddsUpDayByDay(): void
    {
        $this->transaction('2026-09-03', 1000);
        $this->transaction('2026-09-03', 500);
        $this->transaction('2026-09-10', 2000);

        $cumulative = $this->cumulative();

        self::assertSame([0, 0, ...$this->repeat(1500, 7), ...$this->repeat(3500, 6)], $cumulative->current);
        self::assertSame($this->repeat(0, 31), $cumulative->previous);
        self::assertSame(3500, $cumulative->difference);
    }

    /**
     * Choix C / RG-3b — du 1er à aujourd'hui inclus, sans le mois d'avant ni le futur.
     */
    public function testCurrentMonthStopsAtToday(): void
    {
        $this->transaction('2026-08-31', 700);
        $this->transaction('2026-09-01', 100);
        $this->transaction('2026-09-15', 200);
        $this->transaction('2026-09-16', 9000);

        self::assertSame([...$this->repeat(100, 14), 300], $this->cumulative()->current);
    }

    /**
     * Choix C — le mois précédent est tracé du 1er au dernier jour.
     */
    public function testPreviousMonthCoversTheWholeMonth(): void
    {
        $this->transaction('2026-07-31', 9000);
        $this->transaction('2026-08-01', 100);
        $this->transaction('2026-08-31', 200);
        $this->transaction('2026-09-01', 9000);

        self::assertSame([...$this->repeat(100, 30), 300], $this->cumulative()->previous);
    }

    /**
     * Choix D — écart au même jour : négatif quand on a moins dépensé.
     */
    public function testDifferenceComparesTheSameDay(): void
    {
        $this->transaction('2026-08-10', 5000);
        $this->transaction('2026-08-20', 9000);
        $this->transaction('2026-09-05', 2000);

        self::assertSame(-3000, $this->cumulative()->difference);
    }

    /**
     * Choix D — le 31 mars se compare au dernier jour de février.
     */
    public function testDifferenceOnADayMissingFromThePreviousMonth(): void
    {
        $this->transaction('2027-02-10', 2000);
        $this->transaction('2027-02-28', 1000);
        $this->transaction('2027-03-31', 500);

        self::mockTime('2027-03-31 12:00:00');

        $cumulative = $this->cumulative();

        self::assertSame([...$this->repeat(0, 9), ...$this->repeat(2000, 18), 3000], $cumulative->previous);
        self::assertSame([...$this->repeat(0, 30), 500], $cumulative->current);
        self::assertSame(-2500, $cumulative->difference);
    }

    /**
     * Choix G — en janvier, le mois précédent est décembre de l'année d'avant.
     */
    public function testCumulativeCrossesTheYear(): void
    {
        $this->transaction('2026-12-31', 400);

        self::mockTime('2027-01-10 12:00:00');

        $cumulative = $this->cumulative();

        self::assertSame('2027-01-01', $cumulative->month->format('Y-m-d'));
        self::assertSame([...$this->repeat(0, 30), 400], $cumulative->previous);
        self::assertSame($this->repeat(0, 10), $cumulative->current);
    }

    /**
     * Choix A / RG-9 — seules les dépenses sont cumulées.
     */
    public function testCumulativeLeavesIncomesOut(): void
    {
        $this->income('2026-08-02', 200000);
        $this->income('2026-09-02', 200000);

        $cumulative = $this->cumulative();

        self::assertSame($this->repeat(0, 15), $cumulative->current);
        self::assertSame($this->repeat(0, 31), $cumulative->previous);
    }

    /**
     * RG-7 — la corbeille ne compte dans aucune des deux courbes.
     */
    public function testCumulativeIgnoresTrash(): void
    {
        $this->transaction('2026-08-10', 5000, trashed: true);
        $this->transaction('2026-09-03', 1000, trashed: true);

        $cumulative = $this->cumulative();

        self::assertSame($this->repeat(0, 15), $cumulative->current);
        self::assertSame($this->repeat(0, 31), $cumulative->previous);
    }

    /**
     * RG-1 — les dépenses de Bob n'entrent pas dans les courbes d'Alice.
     */
    public function testCumulativeIgnoresOtherAccounts(): void
    {
        $bob = $this->user('bob@my-money.test');
        $bobGroceries = $this->category('Courses de Bob', owner: $bob);
        $this->transaction('2026-08-10', 5000, $bobGroceries);
        $this->transaction('2026-09-03', 1000, $bobGroceries);

        $cumulative = $this->cumulative();

        self::assertSame($this->repeat(0, 15), $cumulative->current);
        self::assertSame($this->repeat(0, 31), $cumulative->previous);
    }

    /**
     * Choix A — une catégorie archivée garde ses dépenses dans le cumul.
     */
    public function testCumulativeIncludesArchivedCategories(): void
    {
        $this->transaction('2026-09-03', 1000, $this->category('Ancienne', archived: true));

        self::assertSame([0, 0, ...$this->repeat(1000, 13)], $this->cumulative()->current);
    }
}
