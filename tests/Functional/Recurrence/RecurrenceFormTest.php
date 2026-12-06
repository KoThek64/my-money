<?php

declare(strict_types=1);

namespace App\Tests\Functional\Recurrence;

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
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * F03 / RG-1 / RG-2 / RG-4 / RG-5 — création d'une récurrence ; RG-6c — modification.
 */
final class RecurrenceFormTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    private User $user;

    private Uuid $rent;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::mockTime('2026-09-12 12:00:00');
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM "user"');

        $this->user = $this->createUser('alice@my-money.test');
        $this->rent = $this->createCategory('Loyer');

        $this->client->loginUser($this->user);
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function createUser(string $email): User
    {
        $user = new User();
        $user->setEmail($email)->setPassword('irrelevant');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function createCategory(
        string $name,
        MovementKindEnum $type = MovementKindEnum::DEPENSE,
        bool $archived = false,
        ?User $owner = null,
    ): Uuid {
        // Après un clear(), l'utilisateur est détaché : on repart d'une référence gérée.
        $owner = $this->entityManager()->getReference(User::class, ($owner ?? $this->user)->getId());

        $category = new Category();
        $category->setName($name)
            ->setType($type)
            ->setColor('#000000')
            ->setIcon('tabler:tag')
            ->setUser($owner);

        if ($archived) {
            $category->setArchivedAt(new \DateTimeImmutable('2026-01-15 10:00:00'));
        }

        $this->entityManager()->persist($category);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $id = $category->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * @param array<string, string> $override
     *
     * @return array<string, string>
     */
    private function fields(array $override = []): array
    {
        return [
            'amount' => '780,50',
            'label' => 'Loyer',
            'dayOfMonth' => '10',
            'category' => (string) $this->rent,
            ...$override,
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(array $fields, string $uri = '/recurrence/create'): void
    {
        // Jeton « stateless » : Symfony valide l'origine de la requête.
        $this->client->request('POST', $uri, [
            'recurrence' => [...$fields, '_token' => 'csrf-token'],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    /**
     * Lu en SQL : le filtre propriétaire ne doit pas masquer la ligne.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->entityManager()->getConnection()->fetchAllAssociative(
            'SELECT amount, label, day_of_month, category_id, user_id, last_generated_month, stopped_at FROM recurrence',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyRow(): array
    {
        $rows = $this->rows();
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function assertRejected(): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->rows());
    }

    /**
     * @return iterable<string, array{string, MovementKindEnum}>
     */
    public static function creationTabs(): iterable
    {
        yield 'dépense par défaut' => ['/recurrence/create', MovementKindEnum::DEPENSE];
        yield 'onglet dépense' => ['/recurrence/create/depense', MovementKindEnum::DEPENSE];
        yield 'onglet revenu' => ['/recurrence/create/revenu', MovementKindEnum::REVENU];
    }

    /**
     * RG-1.3 — rattachée au compte connecté ; RG-5 — le 10 est passé, et c'est la commande qui génère.
     */
    #[DataProvider('creationTabs')]
    public function testValidCreationIsSavedWithoutGeneratingAnything(string $uri, MovementKindEnum $type): void
    {
        $category = MovementKindEnum::REVENU === $type ? $this->createCategory('Salaire', $type) : $this->rent;

        $this->submit($this->fields(['category' => (string) $category]), $uri);

        self::assertResponseRedirects('/recurrence');
        self::assertSame([
            'amount' => 78050,
            'label' => 'Loyer',
            'day_of_month' => 10,
            'category_id' => (string) $category,
            'user_id' => (string) $this->user->getId(),
            'last_generated_month' => '2026-09',
            'stopped_at' => null,
        ], $this->onlyRow());
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM transaction'));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validAmounts(): iterable
    {
        yield 'virgule' => ['12,99', 1299];
        // Le clavier numérique d'un téléphone donne souvent un point.
        yield 'point' => ['12.99', 1299];
        yield 'entier' => ['15', 1500];
        yield 'un centime' => ['0,01', 1];
        yield 'limite de la colonne' => ['21474836,47', 2147483647];
    }

    /**
     * RG-2 — saisi en euros, stocké en centimes entiers.
     */
    #[DataProvider('validAmounts')]
    public function testAmountIsStoredInCents(string $amount, int $cents): void
    {
        $this->submit($this->fields(['amount' => $amount]));

        self::assertResponseRedirects('/recurrence');
        self::assertSame($cents, $this->onlyRow()['amount']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validDays(): iterable
    {
        yield 'premier jour' => ['1', 1];
        yield 'dernier jour possible' => ['31', 31];
    }

    #[DataProvider('validDays')]
    public function testDayBoundsAreAccepted(string $day, int $expected): void
    {
        $this->submit($this->fields(['dayOfMonth' => $day]));

        self::assertResponseRedirects('/recurrence');
        self::assertSame($expected, $this->onlyRow()['day_of_month']);
    }

    public function testLabelAtColumnLimitIsAccepted(): void
    {
        $this->submit($this->fields(['label' => str_repeat('a', 120)]));

        self::assertResponseRedirects('/recurrence');
        self::assertSame(str_repeat('a', 120), $this->onlyRow()['label']);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidFields(): iterable
    {
        yield 'montant vide' => [['amount' => '']];
        yield 'montant nul' => [['amount' => '0']];
        yield 'montant négatif' => [['amount' => '-5']];
        yield 'montant non numérique' => [['amount' => 'abc']];
        yield 'montant au-delà de la colonne' => [['amount' => '21474836,48']];
        // Arrondir changerait le montant sans prévenir.
        yield 'montant à trois décimales' => [['amount' => '12,999']];
        yield 'libellé vide' => [['label' => '']];
        yield 'libellé fait d\'espaces' => [['label' => '   ']];
        yield 'libellé trop long' => [['label' => str_repeat('a', 121)]];
        yield 'jour vide' => [['dayOfMonth' => '']];
        yield 'jour négatif' => [['dayOfMonth' => '-1']];
        yield 'jour 0' => [['dayOfMonth' => '0']];
        yield 'jour 32' => [['dayOfMonth' => '32']];
        yield 'jour non numérique' => [['dayOfMonth' => 'abc']];
        yield 'jour décimal' => [['dayOfMonth' => '5,5']];
        yield 'catégorie absente' => [['category' => '']];
        yield 'catégorie inexistante' => [['category' => '0197c3e0-0000-7000-8000-000000000001']];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('invalidFields')]
    public function testInvalidCreationIsRejected(array $override): void
    {
        $this->submit($this->fields($override));

        $this->assertRejected();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unavailableCategories(): iterable
    {
        yield 'catégorie de revenu sur l\'onglet dépense' => ['/recurrence/create', 'income'];
        yield 'catégorie de dépense sur l\'onglet revenu' => ['/recurrence/create/revenu', 'expense'];
        yield 'catégorie archivée' => ['/recurrence/create', 'archived'];
        yield 'catégorie d\'un autre compte' => ['/recurrence/create', 'other-account'];
    }

    /**
     * RG-1 / RG-4 — seule une catégorie active du compte, du type de l'onglet, est acceptée,
     * même si on force son uuid dans la requête.
     */
    #[DataProvider('unavailableCategories')]
    public function testUnavailableCategoryIsRejected(string $uri, string $scenario): void
    {
        $category = match ($scenario) {
            'income' => $this->createCategory('Salaire', MovementKindEnum::REVENU),
            'expense' => $this->rent,
            'archived' => $this->createCategory('Ancienne salle de sport', archived: true),
            'other-account' => $this->createCategory('Loyer de Bob', owner: $this->createUser('bob@my-money.test')),
            default => throw new \LogicException($scenario),
        };

        $this->submit($this->fields(['category' => (string) $category]), $uri);

        $this->assertRejected();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function protectedFields(): iterable
    {
        yield 'propriétaire' => ['user', '0197c3e0-0000-7000-8000-000000000001'];
        yield 'dernier mois traité' => ['lastGeneratedMonth', '2020-01'];
        yield 'date d\'arrêt' => ['stoppedAt', '2026-09-01 10:00:00'];
    }

    /**
     * Forcer lastGeneratedMonth ferait générer des années de transactions.
     */
    #[DataProvider('protectedFields')]
    public function testProtectedFieldCannotBeSubmitted(string $field, string $value): void
    {
        $this->submit($this->fields([$field => $value]));

        $this->assertRejected();
    }

    /**
     * CSRF — les bons champs, envoyés par une page tierce et sans jeton.
     */
    public function testForgedCreationIsRefused(): void
    {
        $this->client->request('POST', '/recurrence/create', [
            'recurrence' => $this->fields(),
        ], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        $this->assertRejected();
    }

    public function testUnknownTabIsNotFound(): void
    {
        // Sans la route, la 404 ne prouverait rien.
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertSame('app_recurrence_create', $router->match('/recurrence/create/revenu')['_route']);

        $this->client->request('GET', '/recurrence/create/epargne');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Récurrence d'Alice au 5, montant 700 €, déjà générée pour septembre.
     */
    private function createRecurrence(?Uuid $category = null, bool $stopped = false): Uuid
    {
        $entityManager = $this->entityManager();
        $categoryReference = $entityManager->getReference(Category::class, $category ?? $this->rent);

        $recurrence = new Recurrence()
            ->setUser($entityManager->getReference(User::class, $this->user->getId()))
            ->setCategory($categoryReference)
            ->setAmount(70000)
            ->setLabel('Loyer')
            ->setDayOfMonth(5)
            ->setLastGeneratedMonth('2026-09')
            ->setStoppedAt($stopped ? new \DateTimeImmutable('2026-06-01 08:00:00') : null);
        $entityManager->persist($recurrence);
        $entityManager->flush();
        $entityManager->clear();

        $id = $recurrence->getId();
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function recurrenceRow(Uuid $id): array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT amount, label, day_of_month, category_id, user_id, last_generated_month, stopped_at FROM recurrence WHERE id = ?',
            [(string) $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function untouched(?Uuid $category = null, ?string $stoppedAt = null): array
    {
        return [
            'amount' => 70000,
            'label' => 'Loyer',
            'day_of_month' => 5,
            'category_id' => (string) ($category ?? $this->rent),
            'user_id' => (string) $this->user->getId(),
            'last_generated_month' => '2026-09',
            'stopped_at' => $stoppedAt,
        ];
    }

    /**
     * RG-6c — seule la règle change : propriétaire, mois traité et arrêt restent tels quels.
     */
    public function testValidEditUpdatesTheRuleOnly(): void
    {
        $id = $this->createRecurrence();
        $newRent = $this->createCategory('Nouveau loyer');

        $this->submit($this->fields([
            'amount' => '820,00',
            'label' => 'Loyer révisé',
            'dayOfMonth' => '8',
            'category' => (string) $newRent,
        ]), '/recurrence/edit/'.$id);

        self::assertResponseRedirects('/recurrence');
        self::assertSame([
            ...$this->untouched(),
            'amount' => 82000,
            'label' => 'Loyer révisé',
            'day_of_month' => 8,
            'category_id' => (string) $newRent,
        ], $this->recurrenceRow($id));
    }

    /**
     * RG-6c — l'historique réel n'est jamais réécrit.
     */
    public function testEditLeavesGeneratedOccurrencesUnchanged(): void
    {
        $id = $this->createRecurrence();
        $entityManager = $this->entityManager();
        $entityManager->persist(new Transaction()
            ->setUser($entityManager->getReference(User::class, $this->user->getId()))
            ->setCategory($entityManager->getReference(Category::class, $this->rent))
            ->setRecurrence($entityManager->getReference(Recurrence::class, $id))
            ->setAmount(70000)
            ->setLabel('Loyer')
            ->setDate(new \DateTimeImmutable('2026-09-05')));
        $entityManager->flush();
        $entityManager->clear();

        $this->submit($this->fields([
            'amount' => '820,00',
            'label' => 'Loyer révisé',
            'dayOfMonth' => '8',
            'category' => (string) $this->createCategory('Nouveau loyer'),
        ]), '/recurrence/edit/'.$id);

        self::assertResponseRedirects('/recurrence');
        self::assertSame(
            [[
                'amount' => 70000,
                'label' => 'Loyer',
                'date' => '2026-09-05',
                'category_id' => (string) $this->rent,
                'recurrence_id' => (string) $id,
            ]],
            $this->entityManager()->getConnection()->fetchAllAssociative(
                'SELECT amount, label, date, category_id, recurrence_id FROM transaction',
            ),
        );
    }

    /**
     * RG-4 — le type est celui de la catégorie actuelle : une récurrence de revenu reste un revenu.
     */
    public function testIncomeRecurrenceCanBeEdited(): void
    {
        $id = $this->createRecurrence($this->createCategory('Salaire', MovementKindEnum::REVENU));
        $bonus = $this->createCategory('Prime', MovementKindEnum::REVENU);

        $this->submit($this->fields(['category' => (string) $bonus]), '/recurrence/edit/'.$id);

        self::assertResponseRedirects('/recurrence');
        self::assertSame((string) $bonus, $this->recurrenceRow($id)['category_id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEdits(): iterable
    {
        // Les règles du formulaire sont testées à la création : ici, seulement « rien n'est modifié ».
        yield 'catégorie de l\'autre type' => ['income'];
        yield 'autre catégorie archivée' => ['archived'];
        yield 'catégorie d\'un autre compte' => ['other-account'];
        yield 'montant nul' => ['zero'];
        yield 'libellé vide' => ['no-label'];
        yield 'jour 32' => ['day-32'];
    }

    #[DataProvider('invalidEdits')]
    public function testInvalidEditLeavesTheRecurrenceUntouched(string $scenario): void
    {
        $id = $this->createRecurrence();

        $fields = match ($scenario) {
            'income' => ['category' => (string) $this->createCategory('Salaire', MovementKindEnum::REVENU)],
            'archived' => ['category' => (string) $this->createCategory('Ancienne salle de sport', archived: true)],
            'other-account' => ['category' => (string) $this->createCategory('Loyer de Bob', owner: $this->createUser('bob@my-money.test'))],
            'zero' => ['amount' => '0'],
            'no-label' => ['label' => ''],
            'day-32' => ['dayOfMonth' => '32'],
            default => throw new \LogicException($scenario),
        };

        $this->submit($this->fields(['amount' => '820,00', ...$fields]), '/recurrence/edit/'.$id);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($this->untouched(), $this->recurrenceRow($id));
    }

    /**
     * RG-4 — une récurrence garde sa catégorie archivée depuis : on doit pouvoir corriger le reste.
     */
    public function testArchivedCurrentCategoryCanBeKept(): void
    {
        $id = $this->createRecurrence();
        $category = $this->entityManager()->find(Category::class, $this->rent);
        self::assertInstanceOf(Category::class, $category);
        $category->setArchivedAt(new \DateTimeImmutable('2026-09-01 09:00:00'));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $this->submit($this->fields(['amount' => '820,00']), '/recurrence/edit/'.$id);

        self::assertResponseRedirects('/recurrence');
        $row = $this->recurrenceRow($id);
        self::assertSame(82000, $row['amount']);
        self::assertSame((string) $this->rent, $row['category_id']);
    }

    /**
     * RG-4 — en modification, le menu garde la catégorie actuelle même archivée, et rien d'autre en plus.
     */
    #[Group('template')]
    public function testEditMenuOffersActiveCategoriesOfTheSameTypePlusTheCurrentOne(): void
    {
        $id = $this->createRecurrence();
        $insurance = $this->createCategory('Assurance');
        $salary = $this->createCategory('Salaire', MovementKindEnum::REVENU);
        $archived = $this->createCategory('Ancienne salle de sport', archived: true);
        $bobs = $this->createCategory('Loyer de Bob', owner: $this->createUser('bob@my-money.test'));
        $category = $this->entityManager()->find(Category::class, $this->rent);
        self::assertInstanceOf(Category::class, $category);
        $category->setArchivedAt(new \DateTimeImmutable('2026-09-01 09:00:00'));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $crawler = $this->client->request('GET', '/recurrence/edit/'.$id);
        self::assertResponseIsSuccessful();
        $choices = $crawler->filter('select[name="recurrence[category]"] option, input[name="recurrence[category]"]');
        $offered = array_values(array_filter(
            $choices->each(static fn ($choice): string => (string) $choice->attr('value')),
            static fn (string $value): bool => '' !== $value,
        ));

        self::assertEqualsCanonicalizing([(string) $this->rent, (string) $insurance], $offered);
        self::assertNotContains((string) $salary, $offered);
        self::assertNotContains((string) $archived, $offered);
        self::assertNotContains((string) $bobs, $offered);
    }

    #[DataProvider('protectedFields')]
    public function testProtectedFieldCannotBeSubmittedOnEdit(string $field, string $value): void
    {
        $id = $this->createRecurrence();

        $this->submit($this->fields([$field => $value]), '/recurrence/edit/'.$id);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($this->untouched(), $this->recurrenceRow($id));
    }

    /**
     * CSRF — une page tierce ne peut pas modifier une récurrence.
     */
    public function testForgedEditIsRefused(): void
    {
        $id = $this->createRecurrence();

        $this->client->request('POST', '/recurrence/edit/'.$id, [
            'recurrence' => $this->fields(['amount' => '999,00']),
        ], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($this->untouched(), $this->recurrenceRow($id));
    }

    /**
     * Choix 6 — modifier une récurrence arrêtée ne la relance pas.
     */
    public function testStoppedRecurrenceCanBeEditedAndStaysStopped(): void
    {
        $id = $this->createRecurrence(stopped: true);

        $this->submit($this->fields(['amount' => '820,00']), '/recurrence/edit/'.$id);

        self::assertResponseRedirects('/recurrence');
        $row = $this->recurrenceRow($id);
        self::assertSame(82000, $row['amount']);
        self::assertSame('2026-06-01 08:00:00', $row['stopped_at']);
    }
}
