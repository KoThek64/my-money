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
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * RG-1.2 — forcer l'uuid d'un autre compte dans l'URL ne donne jamais accès à sa récurrence.
 */
final class RecurrenceAccessTest extends WebTestCase
{
    private KernelBrowser $client;

    private User $alice;

    private User $bob;

    private Category $bobsCategory;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = new User();
        $this->alice->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $this->bob = new User();
        $this->bob->setEmail('bob@my-money.test')->setPassword('irrelevant');
        $this->bobsCategory = new Category();
        $this->bobsCategory->setName('Loyer')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:home')
            ->setUser($this->bob);

        $this->entityManager()->persist($this->alice);
        $this->entityManager()->persist($this->bob);
        $this->entityManager()->persist($this->bobsCategory);
        $this->entityManager()->flush();

        $this->client->loginUser($this->alice);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    /**
     * Arrêtée pour la réactivation, active sinon : chaque action aurait un effet visible.
     */
    private function bobsRecurrence(bool $stopped): Uuid
    {
        $recurrence = new Recurrence()
            ->setUser($this->bob)
            ->setCategory($this->bobsCategory)
            ->setAmount(70000)
            ->setLabel('Loyer de Bob')
            ->setDayOfMonth(5)
            ->setLastGeneratedMonth('2026-05')
            ->setStoppedAt($stopped ? new \DateTimeImmutable('2026-05-20 08:00:00') : null);
        $this->entityManager()->persist($recurrence);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $id = $recurrence->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Uuid $id): array
    {
        // En SQL : le filtre propriétaire ne doit pas masquer la ligne de Bob.
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT amount, label, day_of_month, last_generated_month, stopped_at FROM recurrence WHERE id = ?',
            [(string) $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, bool}>
     */
    public static function requests(): iterable
    {
        yield 'formulaire de modification' => ['GET', '/recurrence/edit/%s', [], false];
        yield 'modification' => ['POST', '/recurrence/edit/%s', ['recurrence' => [
            'amount' => '999,00',
            'label' => 'Piraté',
            'dayOfMonth' => '1',
            '_token' => 'csrf-token',
        ]], false];
        yield 'arrêt' => ['POST', '/recurrence/stop/%s', ['_token' => 'csrf-token'], false];
        yield 'réactivation' => ['POST', '/recurrence/reactivate/%s', ['_token' => 'csrf-token'], true];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('requests')]
    public function testAnotherAccountsRecurrenceIsUnreachable(string $method, string $uri, array $parameters, bool $stopped): void
    {
        $id = $this->bobsRecurrence($stopped);
        $before = $this->row($id);
        $uri = \sprintf($uri, $id);

        // Sans la route, le 404 attendu viendrait du routeur et ne prouverait rien.
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);
        $router->getContext()->setMethod($method);
        $router->match($uri);

        $this->client->request($method, $uri, $parameters, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->row($id));
    }

    /**
     * Défense en profondeur : le filtre SQL ne voit pas une entité déjà en mémoire,
     * c'est alors le voter qui doit refuser.
     *
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('requests')]
    public function testVoterRefusesWhenTheFilterCannotHideTheRow(string $method, string $uri, array $parameters, bool $stopped): void
    {
        $id = $this->bobsRecurrence($stopped);
        $before = $this->row($id);
        $this->client->disableReboot();
        $this->entityManager()->find(Recurrence::class, $id);

        $this->client->request($method, \sprintf($uri, $id), $parameters, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->row($id));
    }
}
