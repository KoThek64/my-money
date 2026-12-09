<?php

declare(strict_types=1);

namespace App\Tests\Functional\Goal;

use App\Entity\Goal;
use App\Entity\User;
use App\Enum\GoalScopeEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * RG-1.2 — forcer l'uuid d'un autre compte dans l'URL ne donne jamais accès à son objectif.
 */
final class GoalAccessTest extends WebTestCase
{
    private KernelBrowser $client;

    private Uuid $bobsGoal;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $entityManager = $this->entityManager();
        $entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $alice = new User();
        $alice->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $bob = new User();
        $bob->setEmail('bob@my-money.test')->setPassword('irrelevant');
        $goal = new Goal()
            ->setUser($bob)
            ->setType(GoalScopeEnum::DEPENSE_GLOBALE)
            ->setAmount(180000);

        $entityManager->persist($alice);
        $entityManager->persist($bob);
        $entityManager->persist($goal);
        $entityManager->flush();
        $entityManager->clear();

        $id = $goal->getId();
        self::assertInstanceOf(Uuid::class, $id);
        $this->bobsGoal = $id;

        $this->client->loginUser($alice);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    /**
     * En SQL : le filtre propriétaire ne doit pas masquer la ligne de Bob.
     *
     * @return array<string, mixed>|false
     */
    private function row(): array|false
    {
        return $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT type, category_id, amount FROM goal WHERE id = ?',
            [(string) $this->bobsGoal],
        );
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function requests(): iterable
    {
        yield 'formulaire de modification' => ['GET', '/goal/edit/%s', []];
        yield 'modification' => ['POST', '/goal/edit/%s', ['goal_edit' => [
            'amount' => '1,00',
            '_token' => 'csrf-token',
        ]]];
        yield 'suppression' => ['POST', '/goal/delete/%s', ['_token' => 'csrf-token']];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('requests')]
    public function testAnotherAccountsGoalIsUnreachable(string $method, string $uri, array $parameters): void
    {
        $before = $this->row();
        self::assertIsArray($before);
        $uri = \sprintf($uri, $this->bobsGoal);

        // Sans la route, le 404 attendu viendrait du routeur et ne prouverait rien.
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);
        $router->getContext()->setMethod($method);
        $router->match($uri);

        $this->client->request($method, $uri, $parameters, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->row());
    }

    /**
     * Défense en profondeur : le filtre SQL ne voit pas une entité déjà en mémoire,
     * c'est alors le voter qui doit refuser.
     *
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('requests')]
    public function testVoterRefusesWhenTheFilterCannotHideTheRow(string $method, string $uri, array $parameters): void
    {
        $before = $this->row();
        self::assertIsArray($before);
        $this->client->disableReboot();
        $this->entityManager()->find(Goal::class, $this->bobsGoal);

        $this->client->request($method, \sprintf($uri, $this->bobsGoal), $parameters, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->row());
    }
}
