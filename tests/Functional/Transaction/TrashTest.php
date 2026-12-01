<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transaction;

use App\Entity\Category;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * RG-7 — écran Corbeille et restauration : POST uniquement, avec jeton CSRF, ses transactions seulement.
 */
final class TrashTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    private User $alice;

    private User $bob;

    private Uuid $trashed;

    private Uuid $active;

    private Uuid $bobsTrashed;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime('2026-09-15 12:00:00');

        $this->entityManager()->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');
        $this->bob = $this->user('bob@my-money.test');
        $groceries = $this->category($this->alice);
        $bobsGroceries = $this->category($this->bob);

        $this->trashed = $this->transaction($groceries, 'Carrefour', '2026-09-12 10:00:00');
        $this->active = $this->transaction($groceries, 'Boulangerie');
        $this->bobsTrashed = $this->transaction($bobsGroceries, 'Courses de Bob', '2026-09-12 10:00:00');

        // Comme en production : la requête relit la base, pas les entités créées ci-dessus.
        $this->entityManager()->clear();
        $this->client->loginUser($this->alice);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email)->setPassword('irrelevant');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function category(User $owner): Category
    {
        $category = new Category();
        $category->setName('Courses')
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:cart')
            ->setUser($owner);
        $this->entityManager()->persist($category);
        $this->entityManager()->flush();

        return $category;
    }

    private function transaction(Category $category, string $label, ?string $deletedAt = null): Uuid
    {
        $transaction = new Transaction()
            ->setUser($category->getUser())
            ->setCategory($category)
            ->setAmount(1250)
            ->setLabel($label)
            ->setDate(new \DateTimeImmutable('2026-09-10'));
        if (null !== $deletedAt) {
            $transaction->setDeletedAt(new \DateTimeImmutable($deletedAt));
        }
        $this->entityManager()->persist($transaction);
        $this->entityManager()->flush();

        $id = $transaction->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, string> $server
     */
    private function restore(Uuid $id, string $method = 'POST', array $parameters = ['_token' => 'csrf-token'], array $server = ['HTTP_SEC_FETCH_SITE' => 'same-origin']): void
    {
        // Le jeton est « stateless » : Symfony valide l'origine de la requête.
        $this->client->request($method, '/trash/restore/'.$id, $parameters, [], $server);
    }

    /**
     * Lu en SQL : la corbeille masquerait la ligne à Doctrine.
     */
    private function deletedAt(Uuid $id): mixed
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT deleted_at FROM transaction WHERE id = ?',
            [(string) $id],
        );
        self::assertIsArray($row, 'La transaction a disparu de la base.');

        return $row['deleted_at'];
    }

    public function testRestoreBringsTheTransactionBackAndStaysOnTheTrash(): void
    {
        $this->restore($this->trashed);

        self::assertResponseRedirects('/trash');
        self::assertNull($this->deletedAt($this->trashed));
    }

    public function testGetIsRefused(): void
    {
        $this->restore($this->trashed, 'GET', []);

        self::assertResponseStatusCodeSame(405);
        self::assertNotNull($this->deletedAt($this->trashed));
    }

    public function testPostWithoutCsrfTokenIsRefused(): void
    {
        $this->restore($this->trashed, parameters: []);

        // InvalidCsrfTokenException est une AuthenticationException : le firewall renvoie au login.
        self::assertResponseRedirects('/login');
        self::assertNotNull($this->deletedAt($this->trashed));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function crossOriginRequests(): iterable
    {
        yield 'Sec-Fetch-Site: cross-site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'Origin étrangère' => [['HTTP_ORIGIN' => 'https://evil.example']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('crossOriginRequests')]
    public function testCrossOriginPostIsRefused(array $server): void
    {
        $this->restore($this->trashed, server: $server);

        self::assertResponseRedirects('/login');
        self::assertNotNull($this->deletedAt($this->trashed));
    }

    public function testOtherAccountsTransactionCannotBeRestored(): void
    {
        $this->restore($this->bobsTrashed);

        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->deletedAt($this->bobsTrashed));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notInTheTrash(): iterable
    {
        yield 'transaction active' => ['active'];
        yield 'identifiant inconnu' => ['unknown'];
    }

    #[DataProvider('notInTheTrash')]
    public function testOnlyATrashedTransactionCanBeRestored(string $case): void
    {
        $this->restore('active' === $case ? $this->active : Uuid::v7());

        self::assertResponseStatusCodeSame(404);
    }

    #[Group('template')]
    public function testTrashListsOwnDeletedTransactionsOnly(): void
    {
        $this->client->request('GET', '/trash');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Carrefour');
        self::assertSelectorTextNotContains('body', 'Boulangerie');
        self::assertSelectorTextNotContains('body', 'Courses de Bob');
    }

    #[Group('template')]
    public function testCountdownIsDisplayed(): void
    {
        $this->client->request('GET', '/trash');

        self::assertSelectorTextContains('body', 'Supprimée il y a 3 jours · effacée dans 27 jours');
    }

    /**
     * Avertissement sous 7 jours restants : 27 et 7 jours n'en ont pas, 6 jours oui.
     */
    #[Group('template')]
    public function testCountdownWarnsUnderSevenDaysLeft(): void
    {
        $groceries = $this->entityManager()->getRepository(Category::class)->findOneBy(['user' => $this->alice]);
        self::assertInstanceOf(Category::class, $groceries);
        $this->transaction($groceries, 'Pharmacie', '2026-08-22 10:00:00');
        $this->transaction($groceries, 'Essence', '2026-08-23 10:00:00');

        $crawler = $this->client->request('GET', '/trash');

        $warnings = $crawler->filter('.trash-warning');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('effacée dans 6 jours', $warnings->text());
    }

    #[Group('template')]
    public function testExplanatoryNoteIsDisplayed(): void
    {
        $this->client->request('GET', '/trash');

        self::assertSelectorTextContains('body', 'Les transactions supprimées sont conservées 30 jours, puis effacées définitivement. Elles ne comptent dans aucun calcul.');
    }

    #[Group('template')]
    public function testEmptyTrashSaysSo(): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'DELETE FROM transaction WHERE id = ?',
            [(string) $this->trashed],
        );

        $this->client->request('GET', '/trash');

        // La corbeille de Bob ne compte pas : celle d'Alice est vide.
        self::assertSelectorTextContains('body', 'Corbeille vide');
    }

    #[Group('template')]
    public function testRestoreIsConfirmed(): void
    {
        $this->restore($this->trashed);
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Transaction restaurée');
    }

    #[Group('template')]
    public function testHistoryLinksToTheTrash(): void
    {
        $crawler = $this->client->request('GET', '/history/2026/09');

        self::assertCount(1, $crawler->filter('a[href="/trash"]'));
    }
}
