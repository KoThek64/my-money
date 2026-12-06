<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recurrence;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * RG-6 / RG-6b — arrêter et réactiver depuis l'écran Récurrences ; les règles de calcul sont testées sur le service.
 */
final class RecurrenceStopReactivateTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime('2026-09-15 12:00:00');
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM "user"');

        $this->user = new User();
        $this->user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $this->entityManager()->persist($this->user);
        $this->entityManager()->flush();

        $this->client->loginUser($this->user);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    /**
     * Récurrence au 10, en retard depuis mai : arrêtée en mai, ou active.
     */
    private function createRecurrence(bool $stopped): Uuid
    {
        $entityManager = $this->entityManager();
        $user = $entityManager->getReference(User::class, $this->user->getId());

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
            ->setDayOfMonth(10)
            ->setLastGeneratedMonth('2026-05')
            ->setStoppedAt($stopped ? new \DateTimeImmutable('2026-05-20 08:00:00') : null);
        $entityManager->persist($category);
        $entityManager->persist($recurrence);
        $entityManager->flush();
        $entityManager->clear();

        $id = $recurrence->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function send(string $action, Uuid $id, string $method = 'POST', array $parameters = ['_token' => 'csrf-token']): void
    {
        // Jeton « stateless » : Symfony valide l'origine de la requête.
        $this->client->request($method, \sprintf('/recurrence/%s/%s', $action, $id), $parameters, [], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ]);
    }

    /**
     * Lu en SQL : la valeur doit être enregistrée, pas seulement posée sur l'objet.
     *
     * @return array<string, mixed>
     */
    private function row(Uuid $id): array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT last_generated_month, stopped_at FROM recurrence WHERE id = ?',
            [(string) $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    public function testStopStopsTheRecurrenceAndReturnsToTheList(): void
    {
        $id = $this->createRecurrence(stopped: false);

        $this->send('stop', $id);

        self::assertResponseRedirects('/recurrence');
        self::assertSame(['last_generated_month' => '2026-05', 'stopped_at' => '2026-09-15 12:00:00'], $this->row($id));
    }

    public function testReactivateRestartsFromTodayAndReturnsToTheList(): void
    {
        $id = $this->createRecurrence(stopped: true);

        $this->send('reactivate', $id);

        self::assertResponseRedirects('/recurrence');
        self::assertSame(['last_generated_month' => '2026-09', 'stopped_at' => null], $this->row($id));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function actions(): iterable
    {
        yield 'arrêt' => ['stop', false];
        yield 'réactivation' => ['reactivate', true];
    }

    /**
     * Un lien (GET) ne doit jamais changer l'état : un robot qui suit les liens arrêterait tout.
     */
    #[DataProvider('actions')]
    public function testGetIsRefused(string $action, bool $stopped): void
    {
        $id = $this->createRecurrence($stopped);
        $before = $this->row($id);

        $this->send($action, $id, 'GET', []);

        self::assertResponseStatusCodeSame(405);
        self::assertSame($before, $this->row($id));
    }

    #[DataProvider('actions')]
    public function testPostWithoutCsrfTokenIsRefused(string $action, bool $stopped): void
    {
        $id = $this->createRecurrence($stopped);
        $before = $this->row($id);

        $this->send($action, $id, 'POST', []);

        // InvalidCsrfTokenException est une AuthenticationException : le firewall renvoie au login.
        self::assertResponseRedirects('/login');
        self::assertSame($before, $this->row($id));
    }
}
