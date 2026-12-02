<?php

declare(strict_types=1);

namespace App\Tests\Integration\Recurrence;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use App\Service\Recurrence\CrudRecurrenceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * RG-5 — à la création, lastGeneratedMonth est le dernier mois déjà traité : rien n'est rattrapé.
 */
#[Group('todo')]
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
}
