<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recurrence;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Service\Recurrence\CrudRecurrenceService;
use App\Service\Recurrence\RecurrenceGeneratorService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * RG-5 — à la création, lastGeneratedMonth est le dernier mois déjà traité : rien n'est rattrapé.
 * RG-6 — arrêter garde l'historique ; réactiver repart d'aujourd'hui, sans rattraper la période d'arrêt.
 */
final class CrudRecurrenceServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function startingMonths(): iterable
    {
        yield 'jour à venir' => ['2026-09-06 12:00:00', 10, '2026-08'];
        yield 'aujourd\'hui à minuit' => ['2026-09-10 00:00:00', 10, '2026-08'];
        yield 'aujourd\'hui à 23 h 59' => ['2026-09-10 23:59:00', 10, '2026-08'];
        yield 'jour déjà passé' => ['2026-09-12 12:00:00', 10, '2026-09'];
        yield 'changement d\'année' => ['2027-01-01 12:00:00', 5, '2026-12'];
        yield 'le 31, dernier jour d\'un mois de 30 jours' => ['2026-09-30 12:00:00', 31, '2026-08'];
        // Le 31 mars « -1 month » donne le 3 mars en PHP.
        yield 'recul d\'un mois depuis le 31' => ['2027-03-31 12:00:00', 31, '2027-02'];
    }

    #[DataProvider('startingMonths')]
    public function testCreationSavesTheLastHandledMonth(string $now, int $dayOfMonth, string $expected): void
    {
        self::bootKernel();
        self::mockTime($now);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $user = new User();
        $user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $category = new Category();
        $category->setName('Loyer')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:home')
            ->setUser($user);
        $entityManager->persist($user);
        $entityManager->persist($category);
        $entityManager->flush();

        /** @var CrudRecurrenceService $service */
        $service = self::getContainer()->get(CrudRecurrenceService::class);
        $service->create(new Recurrence()
            ->setUser($user)
            ->setCategory($category)
            ->setAmount(70000)
            ->setLabel('Loyer')
            ->setDayOfMonth($dayOfMonth));

        // Lu en SQL : la valeur doit être enregistrée, pas seulement posée sur l'objet.
        self::assertSame(
            [$expected],
            $entityManager->getConnection()->fetchFirstColumn('SELECT last_generated_month FROM recurrence'),
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function service(): CrudRecurrenceService
    {
        /** @var CrudRecurrenceService $service */
        $service = self::getContainer()->get(CrudRecurrenceService::class);

        return $service;
    }

    /**
     * Une récurrence d'Alice, telle qu'enregistrée en base, rechargée depuis Doctrine.
     */
    private function recurrence(int $dayOfMonth, string $lastGeneratedMonth, ?string $stoppedAt = null): Recurrence
    {
        self::bootKernel();
        $entityManager = $this->entityManager();
        $entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $user = new User();
        $user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $category = new Category();
        $category->setName('Loyer')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:home')
            ->setUser($user);
        $recurrence = new Recurrence()
            ->setUser($user)
            ->setCategory($category)
            ->setAmount(70000)
            ->setLabel('Loyer')
            ->setDayOfMonth($dayOfMonth)
            ->setLastGeneratedMonth($lastGeneratedMonth)
            ->setStoppedAt(null === $stoppedAt ? null : new \DateTimeImmutable($stoppedAt));
        $entityManager->persist($user);
        $entityManager->persist($category);
        $entityManager->persist($recurrence);
        $entityManager->flush();
        $entityManager->clear();

        $reloaded = $entityManager->find(Recurrence::class, $recurrence->getId());
        self::assertInstanceOf(Recurrence::class, $reloaded);

        return $reloaded;
    }

    /**
     * Lu en SQL : la valeur doit être enregistrée, pas seulement posée sur l'objet.
     *
     * @return array{last_generated_month: string|null, stopped_at: string|null}
     */
    private function row(): array
    {
        /** @var array{last_generated_month: string|null, stopped_at: string|null} $row */
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT last_generated_month, stopped_at FROM recurrence',
        );

        return $row;
    }

    public function testStopSavesTheClockDateAndKeepsTheHistory(): void
    {
        $recurrence = $this->recurrence(10, '2026-09');
        self::mockTime('2026-09-15 12:00:00');
        $entityManager = $this->entityManager();
        $entityManager->persist(new Transaction()
            ->setUser($recurrence->getUser())
            ->setCategory($recurrence->getCategory())
            ->setRecurrence($recurrence)
            ->setAmount(70000)
            ->setLabel('Loyer')
            ->setDate(new \DateTimeImmutable('2026-09-10')));
        $entityManager->flush();

        $this->service()->stop($recurrence);

        self::assertSame(['last_generated_month' => '2026-09', 'stopped_at' => '2026-09-15 12:00:00'], $this->row());
        self::assertSame(
            [['amount' => 70000, 'date' => '2026-09-10', 'deleted_at' => null]],
            $entityManager->getConnection()->fetchAllAssociative('SELECT amount, date, deleted_at FROM transaction'),
        );
    }

    public function testStoppingAgainKeepsTheFirstStopDate(): void
    {
        $recurrence = $this->recurrence(10, '2026-09', '2026-09-01 08:00:00');
        self::mockTime('2026-09-15 12:00:00');

        $this->service()->stop($recurrence);

        self::assertSame('2026-09-01 08:00:00', $this->row()['stopped_at']);
    }

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function reactivations(): iterable
    {
        yield 'arrêtée en mai, jour passé' => ['2026-09-15 12:00:00', 10, '2026-05', '2026-09'];
        yield 'arrêtée en mai, jour à venir' => ['2026-09-15 12:00:00', 20, '2026-05', '2026-08'];
        yield 'jour = aujourd\'hui' => ['2026-09-15 12:00:00', 15, '2026-05', '2026-08'];
        // Septembre déjà généré avant l'arrêt : reculer le recréerait.
        yield 'ne recule jamais' => ['2026-09-15 12:00:00', 20, '2026-09', '2026-09'];
        yield 'changement d\'année' => ['2027-01-01 12:00:00', 5, '2026-06', '2026-12'];
    }

    /**
     * RG-6b — la période d'arrêt n'est pas rattrapée, et un mois déjà généré ne l'est pas deux fois.
     */
    #[DataProvider('reactivations')]
    public function testReactivationRestartsFromTodayWithoutGoingBack(string $now, int $dayOfMonth, string $lastGeneratedMonth, string $expected): void
    {
        $recurrence = $this->recurrence($dayOfMonth, $lastGeneratedMonth, '2026-05-20 08:00:00');
        self::mockTime($now);

        $this->service()->reactivate($recurrence);

        self::assertSame(['last_generated_month' => $expected, 'stopped_at' => null], $this->row());
    }

    /**
     * Le retard d'une récurrence active est un rattrapage légitime en attente : on n'y touche pas.
     */
    public function testReactivatingAnActiveRecurrenceChangesNothing(): void
    {
        $recurrence = $this->recurrence(10, '2026-05');
        self::mockTime('2026-09-15 12:00:00');

        $this->service()->reactivate($recurrence);

        self::assertSame(['last_generated_month' => '2026-05', 'stopped_at' => null], $this->row());
    }

    /**
     * RG-5 / RG-6b — de bout en bout : après réactivation, la génération ne crée que le mois courant.
     */
    public function testGenerationAfterReactivationSkipsTheStoppedPeriod(): void
    {
        $recurrence = $this->recurrence(20, '2026-05', '2026-05-20 08:00:00');
        self::mockTime('2026-09-15 12:00:00');

        $this->service()->reactivate($recurrence);
        $this->entityManager()->clear();
        // Le 20 septembre arrive : seul ce mois-ci est dû.
        self::mockTime('2026-09-25 12:00:00');
        /** @var RecurrenceGeneratorService $generator */
        $generator = self::getContainer()->get(RecurrenceGeneratorService::class);
        $generator->generate();

        self::assertSame(
            ['2026-09-20'],
            $this->entityManager()->getConnection()->fetchFirstColumn('SELECT date FROM transaction ORDER BY date'),
        );
    }
}
