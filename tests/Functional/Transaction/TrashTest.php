<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transaction;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Uid\Uuid;

/**
 * RG-7 — écran Corbeille et restauration : POST uniquement, avec jeton CSRF, ses transactions seulement.
 * RG-6b — à la restauration d'une occurrence, la récurrence n'est réactivée que sur demande (champ reactivate).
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

    private function transaction(Category $category, string $label, ?string $deletedAt = null, ?Recurrence $recurrence = null): Uuid
    {
        $transaction = new Transaction()
            ->setUser($category->getUser())
            ->setCategory($category)
            ->setRecurrence($recurrence)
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

    /**
     * Occurrence supprimée le 12/09, ce qui a arrêté sa récurrence.
     *
     * @return array{Uuid, string}
     */
    private function trashedOccurrence(User $owner): array
    {
        $owner = $this->entityManager()->find(User::class, $owner->getId());
        self::assertInstanceOf(User::class, $owner);
        $category = $this->category($owner);
        $recurrence = new Recurrence()
            ->setUser($owner)
            ->setCategory($category)
            ->setAmount(1250)
            ->setLabel('Abonnement')
            ->setDayOfMonth(10)
            ->setLastGeneratedMonth('2026-09')
            ->setStoppedAt(new \DateTimeImmutable('2026-09-12 10:00:00'));
        $this->entityManager()->persist($recurrence);
        $this->entityManager()->flush();
        $id = $this->transaction($category, 'Abonnement', '2026-09-12 10:00:00', $recurrence);
        $this->entityManager()->clear();

        return [$id, (string) $recurrence->getId()];
    }

    private function stoppedAt(string $recurrenceId): mixed
    {
        return $this->entityManager()->getConnection()->fetchOne(
            'SELECT stopped_at FROM recurrence WHERE id = ?',
            [$recurrenceId],
        );
    }

    /**
     * Clés de traduction en attente d'affichage, tous types confondus : lues avant de suivre la redirection.
     *
     * @return list<string>
     */
    private function flashes(): array
    {
        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        /** @var list<string> $keys */
        $keys = array_merge(...array_values($session->getFlashBag()->peekAll()));

        return $keys;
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

    public function testRestoreWithReactivateRestartsTheRecurrence(): void
    {
        [$id, $recurrenceId] = $this->trashedOccurrence($this->alice);

        $this->restore($id, parameters: ['_token' => 'csrf-token', 'reactivate' => '1']);

        self::assertResponseRedirects('/trash');
        self::assertNull($this->deletedAt($id));
        self::assertNull($this->stoppedAt($recurrenceId));
        self::assertContains('trash.restore.flash.reactivated', $this->flashes());
        self::assertNotContains('trash.restore.flash.success', $this->flashes());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function withoutReactivate(): iterable
    {
        yield 'champ absent' => [['_token' => 'csrf-token']];
        yield 'reactivate=0' => [['_token' => 'csrf-token', 'reactivate' => '0']];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('withoutReactivate')]
    public function testRestoreWithoutReactivateLeavesTheRecurrenceStopped(array $parameters): void
    {
        [$id, $recurrenceId] = $this->trashedOccurrence($this->alice);

        $this->restore($id, parameters: $parameters);

        self::assertResponseRedirects('/trash');
        self::assertNull($this->deletedAt($id));
        self::assertSame('2026-09-12 10:00:00', $this->stoppedAt($recurrenceId));
        self::assertContains('trash.restore.flash.success', $this->flashes());
        self::assertNotContains('trash.restore.flash.reactivated', $this->flashes());
    }

    /**
     * Décision 6 : rien n'a été réactivé, le message ne doit pas le prétendre.
     */
    public function testReactivateOnASimpleTransactionShowsTheUsualMessage(): void
    {
        $this->restore($this->trashed, parameters: ['_token' => 'csrf-token', 'reactivate' => '1']);

        self::assertResponseRedirects('/trash');
        self::assertNull($this->deletedAt($this->trashed));
        self::assertContains('trash.restore.flash.success', $this->flashes());
        self::assertNotContains('trash.restore.flash.reactivated', $this->flashes());
    }
}
