<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\SemaphoreStore;

/**
 * RG-5 — la tâche planifiée génère les occurrences dues ; les règles de génération sont testées sur le service.
 */
final class RecurrenceGenerateCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string NAME = 'app:recurrence:generate';

    private EntityManagerInterface $entityManager;

    private CommandTester $tester;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->tester = new CommandTester(new Application($kernel)->find(self::NAME));
    }

    /**
     * Crée des récurrences dues au 10, plus une au 20 qui ne l'est pas encore.
     */
    private function recurrences(int $due): void
    {
        $user = new User();
        $user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $category = new Category();
        $category->setName('Abonnements')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:repeat')
            ->setUser($user);
        $this->entityManager->persist($user);
        $this->entityManager->persist($category);

        $days = [...array_fill(0, $due, 10), 20];
        foreach ($days as $index => $day) {
            $this->entityManager->persist(new Recurrence()
                ->setUser($user)
                ->setCategory($category)
                ->setAmount(1000)
                ->setLabel('Abonnement '.$index)
                ->setDayOfMonth($day)
                ->setLastGeneratedMonth('2026-08'));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function transactionCount(): int
    {
        /** @var int $count */
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM transaction');

        return $count;
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function dueRecurrences(): iterable
    {
        yield 'aucune' => [0, 'Aucune transaction générée'];
        yield 'une seule' => [1, 'Une transaction générée'];
        yield 'plusieurs' => [2, '2 transactions générées'];
    }

    /**
     * Choix 4 — le compte rendu dit combien de transactions ont été créées.
     */
    #[DataProvider('dueRecurrences')]
    public function testCommandGeneratesDueOccurrencesAndReportsHowMany(int $due, string $message): void
    {
        $this->recurrences($due);

        $this->tester->execute([]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString($message, $this->tester->getDisplay());
        self::assertSame($due, $this->transactionCount());
    }

    /**
     * Le verrou est rendu à la fin : un second lancement dans le même processus n'est pas bloqué.
     */
    public function testSecondRunIsNotLockedOutAndGeneratesNothing(): void
    {
        $this->recurrences(1);

        $this->tester->execute([]);
        $this->tester->execute([]);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Aucune transaction générée', $this->tester->getDisplay());
        self::assertSame(1, $this->transactionCount());
    }

    /**
     * Choix 7 — deux lancements simultanés créeraient des doublons : le second s'efface, sans erreur pour le cron.
     */
    public function testCommandDoesNothingWhileAnotherRunHoldsTheLock(): void
    {
        $this->recurrences(1);

        // Même stockage que LockableTrait quand on ne lui fournit pas de LockFactory.
        $store = SemaphoreStore::isSupported() ? new SemaphoreStore() : new FlockStore();
        $lock = new LockFactory($store)->createLock(self::NAME);
        self::assertTrue($lock->acquire());

        try {
            $this->tester->execute([]);
        } finally {
            $lock->release();
        }

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('La génération des récurrences est déjà en cours', $this->tester->getDisplay());
        self::assertSame(0, $this->transactionCount());
    }
}
