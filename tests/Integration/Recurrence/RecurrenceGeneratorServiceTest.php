<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recurrence;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Service\Recurrence\RecurrenceGeneratorService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * RG-5 — génération des occurrences : au jour prévu, sans doublon, avec rattrapage des mois manqués.
 */
final class RecurrenceGeneratorServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;

    private User $alice;

    private Category $rent;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->rent = $this->category('Loyer', MovementKindEnum::DEPENSE, $this->alice);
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
        int $dayOfMonth = 10,
        ?string $lastGeneratedMonth = '2026-08',
        string $label = 'Loyer',
        ?Category $category = null,
        int $amount = 78000,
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

    private function generate(): int
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        /** @var RecurrenceGeneratorService $service */
        $service = self::getContainer()->get(RecurrenceGeneratorService::class);

        return $service->generate();
    }

    /**
     * @return list<string>
     */
    private function generatedDates(?Recurrence $recurrence = null): array
    {
        $sql = 'SELECT date FROM transaction';
        $parameters = [];
        if ($recurrence instanceof Recurrence) {
            $sql .= ' WHERE recurrence_id = ?';
            $parameters[] = (string) $recurrence->getId();
        }

        /** @var list<string> $dates */
        $dates = $this->entityManager->getConnection()->fetchFirstColumn($sql.' ORDER BY date', $parameters);

        return $dates;
    }

    private function lastGeneratedMonth(Recurrence $recurrence): ?string
    {
        /** @var string|false|null $month */
        $month = $this->entityManager->getConnection()->fetchOne(
            'SELECT last_generated_month FROM recurrence WHERE id = ?',
            [(string) $recurrence->getId()],
        );

        return false === $month ? null : $month;
    }

    public function testOccurrenceCopiesTheRecurrenceAndBelongsToItsOwner(): void
    {
        $recurrence = $this->recurrence();

        self::assertSame(1, $this->generate());

        self::assertSame(
            [[
                'date' => '2026-09-10',
                'amount' => 78000,
                'label' => 'Loyer',
                'category_id' => (string) $this->rent->getId(),
                'user_id' => (string) $this->alice->getId(),
                'recurrence_id' => (string) $recurrence->getId(),
                'deleted_at' => null,
            ]],
            $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT date, amount, label, category_id, user_id, recurrence_id, deleted_at FROM transaction',
            ),
        );
        self::assertSame('2026-09', $this->lastGeneratedMonth($recurrence));
    }

    /**
     * @return iterable<string, array{string, int, list<string>, string}>
     */
    public static function dueDays(): iterable
    {
        yield 'jour passé' => ['2026-09-15 12:00:00', 10, ['2026-09-10'], '2026-09'];
        yield 'aujourd\'hui à minuit' => ['2026-09-15 00:00:00', 15, ['2026-09-15'], '2026-09'];
        yield 'aujourd\'hui à 23 h 59' => ['2026-09-15 23:59:59', 15, ['2026-09-15'], '2026-09'];
        yield 'demain' => ['2026-09-15 23:59:59', 16, [], '2026-08'];
        yield 'fin du mois' => ['2026-09-15 12:00:00', 30, [], '2026-08'];
    }

    /**
     * Choix 1 — un jour pas encore atteint attend le prochain lancement, sans toucher au mois traité.
     *
     * @param list<string> $expectedDates
     */
    #[DataProvider('dueDays')]
    public function testOccurrenceIsGeneratedOnceItsDayIsReached(string $now, int $dayOfMonth, array $expectedDates, string $expectedMonth): void
    {
        self::mockTime($now);
        $recurrence = $this->recurrence($dayOfMonth);

        self::assertSame(\count($expectedDates), $this->generate());

        self::assertSame($expectedDates, $this->generatedDates());
        self::assertSame($expectedMonth, $this->lastGeneratedMonth($recurrence));
    }

    public function testCurrentMonthAlreadyHandledIsNotGeneratedAgain(): void
    {
        $recurrence = $this->recurrence(lastGeneratedMonth: '2026-09');

        self::assertSame(0, $this->generate());

        self::assertSame([], $this->generatedDates());
        self::assertSame('2026-09', $this->lastGeneratedMonth($recurrence));
    }

    public function testSecondRunGeneratesNothing(): void
    {
        $this->recurrence();

        self::assertSame(1, $this->generate());
        self::assertSame(0, $this->generate());

        self::assertSame(['2026-09-10'], $this->generatedDates());
    }

    /**
     * @return iterable<string, array{string, int, string, list<string>, string}>
     */
    public static function catchUps(): iterable
    {
        yield 'plusieurs mois manqués' => ['2026-09-15 12:00:00', 10, '2026-05', ['2026-06-10', '2026-07-10', '2026-08-10', '2026-09-10'], '2026-09'];
        yield 'mois courant pas encore atteint' => ['2026-09-15 12:00:00', 20, '2026-06', ['2026-07-20', '2026-08-20'], '2026-08'];
        yield 'changement d\'année' => ['2027-01-15 12:00:00', 10, '2026-11', ['2026-12-10', '2027-01-10'], '2027-01'];
    }

    /**
     * RG-5 — aucun trou entre le dernier mois traité et aujourd'hui.
     *
     * @param list<string> $expectedDates
     */
    #[DataProvider('catchUps')]
    public function testMissedMonthsAreCaughtUp(string $now, int $dayOfMonth, string $lastGeneratedMonth, array $expectedDates, string $expectedMonth): void
    {
        self::mockTime($now);
        $recurrence = $this->recurrence($dayOfMonth, $lastGeneratedMonth);

        self::assertSame(\count($expectedDates), $this->generate());

        self::assertSame($expectedDates, $this->generatedDates());
        self::assertSame($expectedMonth, $this->lastGeneratedMonth($recurrence));
    }

    /**
     * @return iterable<string, array{string, int, string, list<string>}>
     */
    public static function shortMonths(): iterable
    {
        yield 'le 31 en février' => ['2027-02-28 12:00:00', 31, '2027-01', ['2027-02-28']];
        yield 'le 31 en février d\'une année bissextile' => ['2028-02-29 12:00:00', 31, '2028-01', ['2028-02-29']];
        yield 'le 30 en février' => ['2027-02-28 12:00:00', 30, '2027-01', ['2027-02-28']];
        yield 'le 31 en avril' => ['2027-04-30 12:00:00', 31, '2027-03', ['2027-04-30']];
        // Le rabattement de février ne doit pas déteindre sur mars.
        yield 'rattrapage de janvier à mars' => ['2027-03-31 12:00:00', 31, '2026-12', ['2027-01-31', '2027-02-28', '2027-03-31']];
        yield 'veille du dernier jour de février' => ['2027-02-27 12:00:00', 31, '2027-01', []];
    }

    /**
     * RG-5 — un jour absent du mois est rabattu sur son dernier jour.
     *
     * @param list<string> $expectedDates
     */
    #[DataProvider('shortMonths')]
    public function testMissingDayFallsBackOnTheLastDayOfTheMonth(string $now, int $dayOfMonth, string $lastGeneratedMonth, array $expectedDates): void
    {
        self::mockTime($now);
        $this->recurrence($dayOfMonth, $lastGeneratedMonth);

        self::assertSame(\count($expectedDates), $this->generate());

        self::assertSame($expectedDates, $this->generatedDates());
    }

    /**
     * RG-6 — une récurrence arrêtée ne génère plus rien.
     */
    public function testStoppedRecurrenceIsIgnored(): void
    {
        $recurrence = $this->recurrence(lastGeneratedMonth: '2026-06', stopped: true);

        self::assertSame(0, $this->generate());

        self::assertSame([], $this->generatedDates());
        self::assertSame('2026-06', $this->lastGeneratedMonth($recurrence));
    }

    /**
     * Choix 3 — sans mois de départ, on ne sait pas quoi rattraper.
     */
    public function testRecurrenceWithoutLastGeneratedMonthIsIgnored(): void
    {
        $orphan = $this->recurrence(lastGeneratedMonth: null, label: 'Sans départ');
        $recurrence = $this->recurrence();

        self::assertSame(1, $this->generate());

        self::assertSame([], $this->generatedDates($orphan));
        self::assertNull($this->lastGeneratedMonth($orphan));
        self::assertSame(['2026-09-10'], $this->generatedDates($recurrence));
    }

    /**
     * Choix 2 — archiver une catégorie n'arrête pas les récurrences qui l'utilisent.
     */
    public function testRecurrenceOfAnArchivedCategoryIsStillGenerated(): void
    {
        $recurrence = $this->recurrence();
        $this->rent->setArchivedAt(new \DateTimeImmutable('2026-09-01 10:00:00'));
        $this->entityManager->flush();

        self::assertSame(1, $this->generate());

        self::assertSame(['2026-09-10'], $this->generatedDates($recurrence));
    }

    /**
     * RG-1 — la commande tourne sans utilisateur connecté : chaque occurrence revient au propriétaire de sa récurrence.
     */
    public function testEveryAccountIsGeneratedForItsOwner(): void
    {
        $bob = $this->user('bob@my-money.test');
        $bobsRent = $this->category('Loyer de Bob', MovementKindEnum::DEPENSE, $bob);
        $this->recurrence(label: 'Loyer d\'Alice');
        $this->recurrence(label: 'Loyer de Bob', category: $bobsRent);

        self::assertSame(2, $this->generate());

        self::assertEqualsCanonicalizing(
            [
                ['label' => 'Loyer d\'Alice', 'user_id' => (string) $this->alice->getId(), 'category_id' => (string) $this->rent->getId()],
                ['label' => 'Loyer de Bob', 'user_id' => (string) $bob->getId(), 'category_id' => (string) $bobsRent->getId()],
            ],
            $this->entityManager->getConnection()->fetchAllAssociative('SELECT label, user_id, category_id FROM transaction'),
        );
    }

    public function testCountAddsUpIncomesAndExpenses(): void
    {
        $salary = $this->category('Salaire', MovementKindEnum::REVENU, $this->alice);
        $this->recurrence(lastGeneratedMonth: '2026-07');
        $this->recurrence(label: 'Salaire', category: $salary, amount: 230000);
        $this->recurrence(20, label: 'Assurance');

        self::assertSame(3, $this->generate());

        self::assertSame(
            [['Loyer', 78000, '2026-08-10'], ['Loyer', 78000, '2026-09-10'], ['Salaire', 230000, '2026-09-10']],
            $this->entityManager->getConnection()->fetchAllNumeric('SELECT label, amount, date FROM transaction ORDER BY date, label'),
        );
    }
}
