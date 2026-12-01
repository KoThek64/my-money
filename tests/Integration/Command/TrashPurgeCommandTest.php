<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * RG-7 — la tâche quotidienne efface la corbeille au-delà de 30 jours ; les bornes sont testées sur le service.
 */
final class TrashPurgeCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function expiredTrash(): iterable
    {
        yield 'aucune' => [[], 'Aucune transaction'];
        yield 'une seule' => [['2026-08-01'], 'Une transaction'];
        yield 'plusieurs' => [['2026-08-01', '2026-08-02'], '2 transactions'];
    }

    /**
     * @param list<string> $expired
     */
    #[DataProvider('expiredTrash')]
    public function testCommandPurgesExpiredTrashAndReportsHowMany(array $expired, string $message): void
    {
        $kernel = self::bootKernel();
        self::mockTime('2026-09-15 12:00:00');

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $user = new User();
        $user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $category = new Category();
        $category->setName('Courses')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:cart')
            ->setUser($user);
        $entityManager->persist($user);
        $entityManager->persist($category);

        foreach ([...$expired, '2026-09-14'] as $deletedAt) {
            $entityManager->persist(new Transaction()
                ->setUser($user)
                ->setCategory($category)
                ->setAmount(1000)
                ->setLabel('Supprimée le '.$deletedAt)
                ->setDate(new \DateTimeImmutable('2026-07-30'))
                ->setDeletedAt(new \DateTimeImmutable($deletedAt)));
        }
        $entityManager->flush();
        $entityManager->clear();

        $tester = new CommandTester(new Application($kernel)->find('app:trash:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertSame(
            ['Supprimée le 2026-09-14'],
            $entityManager->getConnection()->fetchFirstColumn('SELECT label FROM transaction'),
        );
    }
}
