<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stats;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Model\CategoryExpense;
use App\Service\Stats\StatsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * F05 — camembert : dépenses du mois par catégorie, de la plus grosse à la plus petite.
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
}
