<?php

declare(strict_types=1);

namespace App\Tests\Integration\Goal;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Goal;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\GaugeLevelEnum;
use App\Enum\GoalScopeEnum;
use App\Enum\MovementKindEnum;
use App\Model\GoalOverview;
use App\Model\GoalProgress;
use App\Service\Goal\GoalProgressService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * F04 / RG-10 — jauges des objectifs pour un mois : dépensé, reste, couleur ; épargne atteinte ou non.
 */
final class GoalProgressServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private GoalProgressService $service;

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

        /** @var GoalProgressService $service */
        $service = self::getContainer()->get(GoalProgressService::class);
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

        // month() relit la base après un clear() : on repart de références.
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

    private function income(string $date, int $amount): void
    {
        $this->transaction($date, $amount, $this->salary);
    }

    private function goal(GoalScopeEnum $type, int $amount, ?Category $category = null, ?User $owner = null): Goal
    {
        $categoryRef = null;
        if ($category instanceof Category) {
            $categoryRef = $this->entityManager->getReference(Category::class, $category->getId());
        }
        $ownerRef = $this->entityManager->getReference(User::class, ($owner ?? $this->alice)->getId());

        $goal = new Goal()
            ->setUser($ownerRef)
            ->setType($type)
            ->setCategory($categoryRef)
            ->setAmount($amount);
        $this->entityManager->persist($goal);
        $this->entityManager->flush();

        return $goal;
    }

    private function month(int $year = 2026, int $month = 9): GoalOverview
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->month($year, $month);
    }

    private function global(int $year = 2026, int $month = 9): GoalProgress
    {
        $global = $this->month($year, $month)->global;
        self::assertInstanceOf(GoalProgress::class, $global);

        return $global;
    }

    /**
     * @return list<string|null>
     */
    private function categoryNames(GoalOverview $overview): array
    {
        return array_map(
            static fn (GoalProgress $progress): ?string => $progress->goal->getCategory()?->getName(),
            $overview->categories,
        );
    }

    /**
     * RG-10 — optionnels : sans objectif, aucune jauge, même avec des dépenses.
     */
    public function testNoGoalMeansNoGauge(): void
    {
        $this->transaction('2026-09-05', 12000);

        $overview = $this->month();

        self::assertNull($overview->global);
        self::assertSame([], $overview->categories);
        self::assertNull($overview->savings);
    }

    public function testGlobalGoalAddsUpAllExpensesOfTheMonth(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-09-03', 12000);
        $this->transaction('2026-09-10', 3500, $this->restaurant);

        $global = $this->global();

        self::assertSame(100000, $global->goal->getAmount());
        self::assertSame(15500, $global->spent);
        self::assertSame(84500, $global->remaining);
        self::assertSame(GaugeLevelEnum::OK, $global->level);
    }

    /**
     * RG-10 — calcul basé sur les dépenses : un revenu ne remplit pas la jauge.
     */
    public function testIncomesAreNotSpending(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->income('2026-09-05', 230000);
        $this->transaction('2026-09-05', 10000);

        self::assertSame(10000, $this->global()->spent);
    }

    public function testOnlyTheRequestedMonthCounts(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-07-31', 1);
        $this->transaction('2026-08-01', 10);
        $this->transaction('2026-08-31', 100);
        $this->transaction('2026-09-01', 1000);

        self::assertSame(110, $this->global(2026, 8)->spent);
        self::assertSame(1000, $this->global(2026, 9)->spent);
    }

    /**
     * RG-3b — une dépense compte à partir de sa date.
     */
    public function testFutureExpensesDoNotCountYet(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-09-15', 1000);
        $this->transaction('2026-09-16', 2000);

        self::assertSame(1000, $this->global()->spent);
    }

    /**
     * RG-3b — un mois à venir n'a encore rien dépensé.
     */
    public function testFutureMonthHasNothingSpent(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-10-05', 5000);

        $global = $this->global(2026, 10);

        self::assertSame(0, $global->spent);
        self::assertSame(100000, $global->remaining);
        self::assertSame(GaugeLevelEnum::OK, $global->level);
    }

    /**
     * RG-7 — la corbeille est exclue des calculs.
     */
    public function testTrashedExpensesDoNotCount(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-09-05', 1000);
        $this->transaction('2026-09-10', 5000, trashed: true);

        self::assertSame(1000, $this->global()->spent);
    }

    /**
     * RG-1 — les objectifs de Bob ne donnent aucune jauge à Alice.
     */
    public function testOtherAccountsGoalsStayOut(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 99900, owner: $bob);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 99900, $this->category('Courses de Bob', owner: $bob), $bob);
        $this->goal(GoalScopeEnum::EPARGNE, 99900, owner: $bob);

        $overview = $this->month();

        self::assertNull($overview->global);
        self::assertSame([], $overview->categories);
        self::assertNull($overview->savings);
    }

    /**
     * RG-1 — les dépenses de Bob ne remplissent pas la jauge d'Alice.
     */
    public function testOtherAccountsExpensesDoNotCount(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-09-05', 1000);
        $this->transaction('2026-09-05', 50000, $this->category('Courses de Bob', owner: $bob));

        self::assertSame(1000, $this->global()->spent);
    }

    /**
     * Choix 13 — le reste devient négatif au-delà du plafond (« Dépassé de 8,00 € »).
     */
    public function testRemainingIsNegativeWhenOverspent(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 100000);
        $this->transaction('2026-09-05', 100800);

        $global = $this->global();

        self::assertSame(-800, $global->remaining);
        self::assertSame(GaugeLevelEnum::DANGER, $global->level);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function thresholds(): iterable
    {
        yield 'rien dépensé' => [1000, 0, 'OK'];
        yield 'juste sous 80 %' => [1000, 799, 'OK'];
        yield 'pile 80 %' => [1000, 800, 'WARNING'];
        yield 'pile 100 %' => [1000, 1000, 'WARNING'];
        yield 'un centime au-delà' => [1000, 1001, 'DANGER'];
        // 266 / 333 = 79,88 % : un pourcentage arrondi donnerait 80 %.
        yield '79,88 %' => [333, 266, 'OK'];
        yield '80,18 %' => [333, 267, 'WARNING'];
        yield '100 % non rond' => [333, 333, 'WARNING'];
        // 334 / 333 = 100,3 % : un pourcentage arrondi donnerait 100 %.
        yield '100,3 %' => [333, 334, 'DANGER'];
    }

    /**
     * RG-10 / choix 12 — 🟢 < 80 % · 🟠 80–100 % inclus · 🔴 > 100 %, sans arrondi.
     */
    #[DataProvider('thresholds')]
    public function testGaugeLevelFollowsTheThresholds(int $amount, int $spent, string $expectedLevel): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, $amount);
        if ($spent > 0) {
            $this->transaction('2026-09-05', $spent);
        }

        self::assertSame($expectedLevel, $this->global()->level->name);
    }

    /**
     * Choix A1 — sans historique des montants, un mois passé utilise le plafond actuel.
     */
    public function testPastMonthUsesTheCurrentAmount(): void
    {
        $goal = $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 50000);
        $goal->setAmount(10000);
        $this->entityManager->flush();
        $this->transaction('2026-08-10', 9000);

        $global = $this->global(2026, 8);

        self::assertSame(1000, $global->remaining);
        self::assertSame(GaugeLevelEnum::WARNING, $global->level);
    }

    public function testCategoryGoalOnlyCountsItsCategory(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 20000, $this->groceries);
        $this->transaction('2026-09-05', 5000);
        $this->transaction('2026-09-06', 3000, $this->restaurant);

        $overview = $this->month();

        self::assertNull($overview->global);
        self::assertCount(1, $overview->categories);
        self::assertSame('Courses', $overview->categories[0]->goal->getCategory()?->getName());
        self::assertSame(5000, $overview->categories[0]->spent);
        self::assertSame(15000, $overview->categories[0]->remaining);
        self::assertSame(GaugeLevelEnum::OK, $overview->categories[0]->level);
    }

    /**
     * Choix 15 — l'objectif d'une catégorie archivée reste calculé.
     */
    public function testArchivedCategoryGoalIsStillComputed(): void
    {
        $gym = $this->category('Salle de sport', archived: true);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 5000, $gym);
        $this->transaction('2026-09-05', 4500, $gym);

        $categories = $this->month()->categories;

        self::assertCount(1, $categories);
        self::assertSame(4500, $categories[0]->spent);
        self::assertSame(GaugeLevelEnum::WARNING, $categories[0]->level);
    }

    public function testCategoryGoalsAreSortedByName(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 6000, $this->restaurant);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 20000, $this->groceries);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 8000, $this->category('Loisirs'));

        self::assertSame(['Courses', 'Loisirs', 'Restaurant'], $this->categoryNames($this->month()));
    }

    public function testCategoryGoalWithoutExpenseIsStillShown(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 20000, $this->groceries);

        $categories = $this->month()->categories;

        self::assertCount(1, $categories);
        self::assertSame(0, $categories[0]->spent);
        self::assertSame(20000, $categories[0]->remaining);
        self::assertSame(GaugeLevelEnum::OK, $categories[0]->level);
    }

    /**
     * RG-8 — épargne du mois = revenus − dépenses, à date, hors corbeille.
     */
    public function testSavingsGoalComparesTheMonthSavings(): void
    {
        $this->goal(GoalScopeEnum::EPARGNE, 60000);
        $this->income('2026-09-05', 230000);
        $this->transaction('2026-09-05', 78000);
        $this->income('2026-08-31', 99999);
        $this->income('2026-09-16', 99999);
        $this->transaction('2026-09-16', 7777);
        $this->transaction('2026-09-10', 5555, trashed: true);

        $savings = $this->month()->savings;

        self::assertNotNull($savings);
        self::assertSame(60000, $savings->goal->getAmount());
        self::assertSame(152000, $savings->saved);
        self::assertTrue($savings->reached);
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function savingsTargets(): iterable
    {
        yield 'pile la cible' => [60000, true];
        yield 'un centime en dessous' => [60001, false];
    }

    /**
     * Choix 14 — atteint dès que l'épargne égale la cible.
     */
    #[DataProvider('savingsTargets')]
    public function testSavingsGoalIsReachedFromTheTarget(int $target, bool $expected): void
    {
        $this->goal(GoalScopeEnum::EPARGNE, $target);
        $this->income('2026-09-05', 60000);

        self::assertSame($expected, $this->month()->savings?->reached);
    }

    /**
     * RG-8 — la désépargne est rendue telle quelle.
     */
    public function testNegativeSavingsAreNotReached(): void
    {
        $this->goal(GoalScopeEnum::EPARGNE, 5000);
        $this->income('2026-09-05', 10000);
        $this->transaction('2026-09-06', 30000);

        $savings = $this->month()->savings;

        self::assertNotNull($savings);
        self::assertSame(-20000, $savings->saved);
        self::assertFalse($savings->reached);
    }

    public function testAllScopesAreComputedTogether(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 150000);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 20000, $this->groceries);
        $this->goal(GoalScopeEnum::EPARGNE, 50000);
        $this->income('2026-09-01', 200000);
        $this->transaction('2026-09-05', 25000);
        $this->transaction('2026-09-06', 10000, $this->restaurant);

        $overview = $this->month();

        self::assertSame(35000, $overview->global?->spent);
        self::assertSame(115000, $overview->global->remaining);
        self::assertSame(GaugeLevelEnum::OK, $overview->global->level);

        self::assertCount(1, $overview->categories);
        self::assertSame(25000, $overview->categories[0]->spent);
        self::assertSame(-5000, $overview->categories[0]->remaining);
        self::assertSame(GaugeLevelEnum::DANGER, $overview->categories[0]->level);

        self::assertSame(165000, $overview->savings?->saved);
        self::assertTrue($overview->savings->reached);
    }
}
