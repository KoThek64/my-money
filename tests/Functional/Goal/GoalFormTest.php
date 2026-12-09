<?php

declare(strict_types=1);

namespace App\Tests\Functional\Goal;

use App\Entity\Category;
use App\Entity\Goal;
use App\Entity\User;
use App\Enum\GoalScopeEnum;
use App\Enum\MovementKindEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * F04 / RG-10 — créer un objectif (une seule fois par portée) et en modifier le montant.
 */
final class GoalFormTest extends WebTestCase
{
    private KernelBrowser $client;

    private User $user;

    private Uuid $groceries;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM "user"');

        $this->user = $this->createUser('alice@my-money.test');
        $this->groceries = $this->createCategory('Courses');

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

    private function createGoal(GoalScopeEnum $type, ?Uuid $category = null, ?User $owner = null, int $amount = 30000): Uuid
    {
        $entityManager = $this->entityManager();

        $goal = new Goal()
            ->setUser($entityManager->getReference(User::class, ($owner ?? $this->user)->getId()))
            ->setType($type)
            ->setCategory($category instanceof Uuid ? $entityManager->getReference(Category::class, $category) : null)
            ->setAmount($amount);
        $entityManager->persist($goal);
        $entityManager->flush();
        $entityManager->clear();

        $id = $goal->getId();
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
            'type' => GoalScopeEnum::DEPENSE_CATEGORIE->value,
            'category' => (string) $this->groceries,
            'amount' => '200,00',
            ...$override,
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(array $fields, string $uri = '/goal/create', string $formName = 'goal'): void
    {
        // Jeton « stateless » : Symfony valide l'origine de la requête.
        $this->client->request('POST', $uri, [
            $formName => [...$fields, '_token' => 'csrf-token'],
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
            'SELECT type, category_id, amount, user_id FROM goal WHERE user_id = ? ORDER BY created_at, type',
            [(string) $this->user->getId()],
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

    /**
     * @return array<string, mixed>
     */
    private function goalRow(Uuid $id): array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT type, category_id, amount, user_id FROM goal WHERE id = ?',
            [(string) $id],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function assertRejected(): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->rows());
    }

    /**
     * @return iterable<string, array{GoalScopeEnum, bool}>
     */
    public static function scopes(): iterable
    {
        yield 'dépense globale' => [GoalScopeEnum::DEPENSE_GLOBALE, false];
        yield 'dépense par catégorie' => [GoalScopeEnum::DEPENSE_CATEGORIE, true];
        yield 'épargne' => [GoalScopeEnum::EPARGNE, false];
    }

    /**
     * RG-1.3 — rattaché au compte connecté ; la catégorie n'existe que pour la portée « catégorie ».
     */
    #[DataProvider('scopes')]
    public function testValidCreationIsSaved(GoalScopeEnum $type, bool $withCategory): void
    {
        $fields = ['type' => $type->value];
        if (!$withCategory) {
            $fields['category'] = '';
        }

        $this->submit($this->fields($fields));

        self::assertResponseRedirects('/goal');
        self::assertSame([
            'type' => $type->value,
            'category_id' => $withCategory ? (string) $this->groceries : null,
            'amount' => 20000,
            'user_id' => (string) $this->user->getId(),
        ], $this->onlyRow());
    }

    /**
     * RG-2 — saisi en euros, stocké en centimes (les cas limites sont couverts par les transactions).
     */
    public function testAmountIsStoredInCents(): void
    {
        $this->submit($this->fields(['amount' => '12,99']));

        self::assertResponseRedirects('/goal');
        self::assertSame(1299, $this->onlyRow()['amount']);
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
        // Sans catégorie : sinon « catégorie non autorisée » refuserait la requête à la place de la règle testée.
        yield 'portée vide' => [['type' => '', 'category' => '']];
        yield 'portée inconnue' => [['type' => 'mensuel', 'category' => '']];
        yield 'portée « catégorie » sans catégorie' => [['category' => '']];
        yield 'dépense globale avec une catégorie' => [['type' => GoalScopeEnum::DEPENSE_GLOBALE->value]];
        yield 'épargne avec une catégorie' => [['type' => GoalScopeEnum::EPARGNE->value]];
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
     * @return iterable<string, array{string}>
     */
    public static function unavailableCategories(): iterable
    {
        yield 'catégorie de revenu' => ['income'];
        yield 'catégorie archivée' => ['archived'];
        yield 'catégorie d\'un autre compte' => ['other-account'];
    }

    /**
     * RG-1 / RG-4 / RG-10 — un plafond ne porte que sur une catégorie de dépense active du compte,
     * même si on force son uuid dans la requête.
     */
    #[DataProvider('unavailableCategories')]
    public function testUnavailableCategoryIsRejected(string $scenario): void
    {
        $category = match ($scenario) {
            'income' => $this->createCategory('Salaire', MovementKindEnum::REVENU),
            'archived' => $this->createCategory('Ancienne salle de sport', archived: true),
            'other-account' => $this->createCategory('Courses de Bob', owner: $this->createUser('bob@my-money.test')),
            default => throw new \LogicException($scenario),
        };

        $this->submit($this->fields(['category' => (string) $category]));

        $this->assertRejected();
    }

    /**
     * @return iterable<string, array{GoalScopeEnum, bool}>
     */
    public static function duplicates(): iterable
    {
        yield 'deuxième objectif global' => [GoalScopeEnum::DEPENSE_GLOBALE, false];
        yield 'deuxième objectif d\'épargne' => [GoalScopeEnum::EPARGNE, false];
        yield 'deuxième objectif sur la même catégorie' => [GoalScopeEnum::DEPENSE_CATEGORIE, true];
    }

    /**
     * RG-10 — un seul objectif par portée : refusé proprement (422), pas par une erreur de la base (500).
     */
    #[DataProvider('duplicates')]
    public function testDuplicateScopeIsRejected(GoalScopeEnum $type, bool $withCategory): void
    {
        $this->createGoal($type, $withCategory ? $this->groceries : null);

        $fields = ['type' => $type->value];
        if (!$withCategory) {
            $fields['category'] = '';
        }
        $this->submit($this->fields($fields));

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->rows());
    }

    /**
     * RG-10 — l'unicité est par portée, pas plus large.
     */
    public function testDistinctScopesCoexist(): void
    {
        $leisure = $this->createCategory('Loisirs');

        $this->submit($this->fields(['type' => GoalScopeEnum::DEPENSE_GLOBALE->value, 'category' => '']));
        $this->submit($this->fields(['type' => GoalScopeEnum::EPARGNE->value, 'category' => '']));
        $this->submit($this->fields());
        $this->submit($this->fields(['category' => (string) $leisure]));

        self::assertResponseRedirects('/goal');
        self::assertCount(4, $this->rows());
    }

    /**
     * RG-1 — l'objectif global de Bob n'empêche pas Alice d'avoir le sien.
     */
    public function testOtherAccountsGoalDoesNotBlockMine(): void
    {
        $this->createGoal(GoalScopeEnum::DEPENSE_GLOBALE, owner: $this->createUser('bob@my-money.test'));

        $this->submit($this->fields(['type' => GoalScopeEnum::DEPENSE_GLOBALE->value, 'category' => '']));

        self::assertResponseRedirects('/goal');
        self::assertSame(GoalScopeEnum::DEPENSE_GLOBALE->value, $this->onlyRow()['type']);
    }

    public function testProtectedFieldCannotBeSubmitted(): void
    {
        $this->submit($this->fields(['user' => '0197c3e0-0000-7000-8000-000000000001']));

        $this->assertRejected();
    }

    /**
     * CSRF — les bons champs, envoyés par une page tierce et sans jeton.
     */
    public function testForgedCreationIsRefused(): void
    {
        $this->client->request('POST', '/goal/create', [
            'goal' => $this->fields(),
        ], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        $this->assertRejected();
    }

    /**
     * RG-10 — modifiable à tout moment : seul le montant change.
     */
    public function testEditChangesOnlyTheAmount(): void
    {
        $id = $this->createGoal(GoalScopeEnum::DEPENSE_CATEGORIE, $this->groceries);

        $this->submit(['amount' => '50'], '/goal/edit/'.$id, 'goal_edit');

        self::assertResponseRedirects('/goal');
        self::assertSame([
            'type' => GoalScopeEnum::DEPENSE_CATEGORIE->value,
            'category_id' => (string) $this->groceries,
            'amount' => 5000,
            'user_id' => (string) $this->user->getId(),
        ], $this->goalRow($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lockedFields(): iterable
    {
        yield 'portée' => ['type'];
        yield 'catégorie' => ['category'];
    }

    /**
     * Choix 4 — portée et catégorie sont fixées à la création.
     */
    #[DataProvider('lockedFields')]
    public function testEditCannotChangeScopeOrCategory(string $field): void
    {
        $id = $this->createGoal(GoalScopeEnum::DEPENSE_CATEGORIE, $this->groceries);
        $before = $this->goalRow($id);
        $value = 'type' === $field ? GoalScopeEnum::EPARGNE->value : (string) $this->createCategory('Loisirs');

        $this->submit(['amount' => '50', $field => $value], '/goal/edit/'.$id, 'goal_edit');

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->goalRow($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEdits(): iterable
    {
        // Un montant vidé ne doit pas finir en erreur 500 (setter non nullable).
        yield 'montant vide' => [''];
        yield 'montant nul' => ['0'];
    }

    #[DataProvider('invalidEdits')]
    public function testInvalidEditIsRejected(string $amount): void
    {
        $id = $this->createGoal(GoalScopeEnum::DEPENSE_GLOBALE);
        $before = $this->goalRow($id);

        $this->submit(['amount' => $amount], '/goal/edit/'.$id, 'goal_edit');

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->goalRow($id));
    }
}
