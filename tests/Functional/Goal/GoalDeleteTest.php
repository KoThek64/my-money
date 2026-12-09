<?php

declare(strict_types=1);

namespace App\Tests\Functional\Goal;

use App\Entity\Goal;
use App\Entity\User;
use App\Enum\GoalScopeEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * F04 / RG-10 — supprimer un objectif : définitif, pas de corbeille.
 */
final class GoalDeleteTest extends WebTestCase
{
    private KernelBrowser $client;

    private Uuid $goal;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $entityManager = $this->entityManager();
        $entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $user = new User();
        $user->setEmail('alice@my-money.test')->setPassword('irrelevant');
        $goal = new Goal()
            ->setUser($user)
            ->setType(GoalScopeEnum::DEPENSE_GLOBALE)
            ->setAmount(180000);
        $entityManager->persist($user);
        $entityManager->persist($goal);
        $entityManager->flush();
        $entityManager->clear();

        $id = $goal->getId();
        self::assertInstanceOf(Uuid::class, $id);
        $this->goal = $id;

        $this->client->loginUser($user);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function send(string $method = 'POST', array $parameters = ['_token' => 'csrf-token']): void
    {
        // Jeton « stateless » : Symfony valide l'origine de la requête.
        $this->client->request($method, '/goal/delete/'.$this->goal, $parameters, [], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ]);
    }

    private function goalCount(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM goal');
    }

    public function testDeleteRemovesTheGoalAndReturnsToTheList(): void
    {
        $this->send();

        self::assertResponseRedirects('/goal');
        self::assertSame(0, $this->goalCount());
    }

    /**
     * Un lien (GET) ne doit jamais supprimer : un robot qui suit les liens viderait tout.
     */
    public function testGetIsRefused(): void
    {
        $this->send('GET', []);

        self::assertResponseStatusCodeSame(405);
        self::assertSame(1, $this->goalCount());
    }

    public function testPostWithoutCsrfTokenIsRefused(): void
    {
        $this->send('POST', []);

        // InvalidCsrfTokenException est une AuthenticationException : le firewall renvoie au login.
        self::assertResponseRedirects('/login');
        self::assertSame(1, $this->goalCount());
    }
}
