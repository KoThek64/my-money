<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transaction;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Model\MonthlySavings;
use App\Service\Transaction\SavingsService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * F08 / RG-8 — épargne mois par mois (revenus − dépenses) et cumul épargné.
 */
final class SavingsServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private SavingsService $service;

    private User $alice;

    private Category $groceries;

    private Category $salary;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var SavingsService $service */
        $service = self::getContainer()->get(SavingsService::class);
        $this->service = $service;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->groceries = $this->category('Courses', MovementKindEnum::DEPENSE, $this->alice);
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

    private function transaction(string $date, int $amount, ?Category $category = null, bool $trashed = false): void
    {
        $category ??= $this->groceries;

        // history() vide l'EntityManager : on repart de références, sans relire la base.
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

    /**
     * @return list<MonthlySavings>
     */
    private function history(): array
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->history();
    }

    /**
     * @param list<MonthlySavings> $history
     *
     * @return list<string>
     */
    private function months(array $history): array
    {
        return array_map(static fn (MonthlySavings $item): string => $item->month->format('Y-m-d'), $history);
    }

    /**
     * @param list<MonthlySavings> $history
     *
     * @return list<int>
     */
    private function savings(array $history): array
    {
        return array_map(static fn (MonthlySavings $item): int => $item->savings, $history);
    }

    /**
     * @param list<MonthlySavings> $history
     *
     * @return list<int>
     */
    private function cumulative(array $history): array
    {
        return array_map(static fn (MonthlySavings $item): int => $item->cumulative, $history);
    }

    public function testNewAccountHasNoHistory(): void
    {
        self::assertSame([], $this->history());
    }

    /**
     * RG-8 — épargne du mois = revenus − dépenses.
     */
    public function testMonthSavingsAreIncomesMinusExpenses(): void
    {
        $this->income('2026-09-05', 230000);
        $this->transaction('2026-09-05', 78000);
        $this->transaction('2026-09-08', 1599);

        $history = $this->history();

        self::assertCount(1, $history);
        self::assertSame('2026-09-01', $history[0]->month->format('Y-m-d'));
        self::assertSame(230000, $history[0]->incomes);
        self::assertSame(79599, $history[0]->expenses);
        self::assertSame(150401, $history[0]->savings);
        self::assertSame(150401, $history[0]->cumulative);
    }

    /**
     * RG-8 — un mois déficitaire fait baisser le cumul, du plus ancien au plus récent.
     */
    public function testCumulativeAddsUpMonthAfterMonth(): void
    {
        $this->income('2026-07-10', 50000);
        $this->transaction('2026-08-10', 20000);
        $this->income('2026-09-10', 30000);

        $history = $this->history();

        self::assertSame(['2026-07-01', '2026-08-01', '2026-09-01'], $this->months($history));
        self::assertSame([50000, -20000, 30000], $this->savings($history));
        self::assertSame([50000, 30000, 60000], $this->cumulative($history));
    }

    /**
     * RG-8 — la désépargne est rendue telle quelle, jamais ramenée à zéro.
     */
    public function testCumulativeCanBeNegative(): void
    {
        $this->transaction('2026-08-10', 30000);
        $this->income('2026-09-10', 10000);

        self::assertSame([-30000, -20000], $this->cumulative($this->history()));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function gaps(): iterable
    {
        yield 'dans l\'année' => ['2026-06-10', ['2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01']];
        yield 'à cheval sur deux années' => ['2025-11-10', [
            '2025-11-01', '2025-12-01', '2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01',
            '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01',
        ]];
    }

    /**
     * @param list<string> $expectedMonths
     */
    #[DataProvider('gaps')]
    public function testEmptyMonthsAreIncluded(string $firstDate, array $expectedMonths): void
    {
        $this->income($firstDate, 50000);
        $this->transaction('2026-09-10', 10000);

        $history = $this->history();

        self::assertSame($expectedMonths, $this->months($history));

        $between = \array_slice($history, 1, -1);
        self::assertNotEmpty($between);
        foreach ($between as $month) {
            self::assertSame([0, 0, 0, 50000], [$month->incomes, $month->expenses, $month->savings, $month->cumulative]);
        }
        self::assertSame(40000, $history[\count($history) - 1]->cumulative);
    }

    public function testHistoryEndsWithTheCurrentMonth(): void
    {
        $this->income('2026-07-10', 50000);

        $history = $this->history();

        self::assertSame(['2026-07-01', '2026-08-01', '2026-09-01'], $this->months($history));
        self::assertSame(0, $history[2]->savings);
        self::assertSame(50000, $history[2]->cumulative);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function currentMonthDates(): iterable
    {
        yield 'aujourd\'hui' => ['2026-09-15', 40000];
        yield 'demain' => ['2026-09-16', 50000];
    }

    /**
     * RG-3b — une transaction compte à partir de sa date.
     */
    #[DataProvider('currentMonthDates')]
    public function testFutureTransactionsDoNotCount(string $date, int $expectedSavings): void
    {
        $this->income('2026-09-01', 50000);
        $this->transaction($date, 10000);

        $history = $this->history();

        self::assertCount(1, $history);
        self::assertSame($expectedSavings, $history[0]->savings);
    }

    /**
     * RG-3b — un mois futur n'entre pas dans la série, même s'il contient déjà une transaction.
     */
    public function testFutureMonthsAreNotInTheHistory(): void
    {
        $this->transaction('2026-10-05', 10000);

        self::assertSame([], $this->history());

        $this->income('2026-07-10', 50000);

        $history = $this->history();

        self::assertSame(['2026-07-01', '2026-08-01', '2026-09-01'], $this->months($history));
        self::assertSame(50000, $history[2]->cumulative);
    }

    /**
     * RG-7 — la corbeille est exclue, y compris pour fixer le premier mois.
     */
    public function testTrashIsExcluded(): void
    {
        $this->transaction('2026-07-10', 99900, trashed: true);
        $this->income('2026-08-10', 50000);

        $history = $this->history();

        self::assertSame(['2026-08-01', '2026-09-01'], $this->months($history));
        self::assertSame([50000, 50000], $this->cumulative($history));
    }

    /**
     * RG-4 — l'archivage d'une catégorie ne réécrit pas le passé.
     */
    public function testArchivedCategoriesStillCount(): void
    {
        $this->groceries->setArchivedAt(new \DateTimeImmutable('2026-09-01'));
        $this->entityManager->flush();

        $this->income('2026-09-05', 50000);
        $this->transaction('2026-09-05', 10000);

        self::assertSame([40000], $this->savings($this->history()));
    }

    /**
     * RG-1 — les transactions d'un autre compte ne comptent pas et ne fixent pas le premier mois.
     */
    public function testOtherAccountsStayOut(): void
    {
        $bob = $this->user('bob@my-money.test');
        $bobsSalary = $this->category('Salaire de Bob', MovementKindEnum::REVENU, $bob);
        $this->transaction('2026-05-10', 90000, $bobsSalary);
        $this->transaction('2026-09-10', 90000, $bobsSalary);

        $this->income('2026-08-10', 50000);
        $this->transaction('2026-09-05', 10000);

        $history = $this->history();

        self::assertSame(['2026-08-01', '2026-09-01'], $this->months($history));
        self::assertSame([50000, -10000], $this->savings($history));
        self::assertSame([50000, 40000], $this->cumulative($history));
    }
}
