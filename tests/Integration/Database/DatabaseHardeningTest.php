<?php

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Verrouille en base les garanties qu'un `make:migration` à l'aveugle ferait sauter :
 * CHECK amount > 0 et jour de 1 à 31, CASCADE des FK user_id, SET NULL / RESTRICT / CASCADE des autres FK, unicité et cohérence des objectifs.
 */
final class DatabaseHardeningTest extends KernelTestCase
{
    private static function connection(): Connection
    {
        self::bootKernel();

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function amountCheckProvider(): iterable
    {
        yield 'transaction' => ['transaction', 'chk_tx_amount_positive'];
        yield 'recurrence' => ['recurrence', 'chk_rec_amount_positive'];
        yield 'goal' => ['goal', 'chk_goal_amount_positive'];
    }

    /**
     * RG-2 — les montants sont toujours strictement positifs ; le sens
     * (dépense / revenu) est porté par category.type, jamais par le signe.
     */
    #[DataProvider('amountCheckProvider')]
    public function testAmountIsConstrainedToBeStrictlyPositive(string $table, string $constraint): void
    {
        $definition = self::connection()->fetchOne(
            <<<'SQL'
                SELECT pg_get_constraintdef(oid)
                FROM pg_constraint
                WHERE contype = 'c'
                  AND connamespace = 'public'::regnamespace
                  AND conrelid = ?::regclass
                  AND conname = ?
                SQL,
            [$table, $constraint],
        );

        self::assertIsString(
            $definition,
            \sprintf('Le CHECK "%s" a disparu de la table "%s" — une migration l\'a probablement écrasé.', $constraint, $table),
        );
        self::assertStringContainsString('amount > 0', $definition);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function userOwnedTableProvider(): iterable
    {
        yield 'category' => ['category'];
        yield 'recurrence' => ['recurrence'];
        yield 'transaction' => ['transaction'];
        yield 'goal' => ['goal'];
    }

    /**
     * F10 — supprimer un compte doit emporter ses données. Sans ON DELETE,
     * Postgres applique RESTRICT et la suppression devient impossible.
     */
    #[DataProvider('userOwnedTableProvider')]
    public function testUserForeignKeyCascadesOnDelete(string $table): void
    {
        $definition = self::connection()->fetchOne(
            <<<'SQL'
                SELECT pg_get_constraintdef(c.oid)
                FROM pg_constraint c
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
                WHERE c.contype = 'f'
                  AND c.conrelid = ?::regclass
                  AND c.confrelid = 'public."user"'::regclass
                  AND a.attname = 'user_id'
                SQL,
            [$table],
        );

        self::assertIsString($definition, \sprintf('Aucune FK user_id trouvée sur "%s".', $table));
        self::assertStringContainsString(
            'ON DELETE CASCADE',
            $definition,
            \sprintf('La FK user_id de "%s" n\'est plus en CASCADE : la suppression de compte est cassée.', $table),
        );
    }

    private function insertUser(Connection $connection): string
    {
        $id = Uuid::v7()->toRfc4122();

        $connection->executeStatement(
            'INSERT INTO "user" (id, email, roles, password, created_at) VALUES (?, ?, ?, ?, NOW())',
            [$id, \sprintf('%s@my-money.test', $id), '[]', 'irrelevant'],
        );

        return $id;
    }

    private function insertCategory(Connection $connection, string $userId): string
    {
        $id = Uuid::v7()->toRfc4122();

        $connection->executeStatement(
            'INSERT INTO category (id, user_id, name, type, color, icon, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$id, $userId, 'Courses', 'depense', '#000000', 'cart'],
        );

        return $id;
    }

    private function insertGoal(Connection $connection, string $userId, string $type, ?string $categoryId): void
    {
        $connection->executeStatement(
            'INSERT INTO goal (id, user_id, type, category_id, amount, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [Uuid::v7()->toRfc4122(), $userId, $type, $categoryId, 10_000],
        );
    }

    /**
     * RG-10 — cas piégeux : en unicité SQL classique NULL ≠ NULL, donc « global »
     * et « épargne » seraient duplicables à l'infini.
     *
     * @return iterable<string, array{string}>
     */
    public static function nullCategoryScopeProvider(): iterable
    {
        yield 'épargne' => ['epargne'];
        yield 'dépense globale' => ['depense_globale'];
    }

    #[DataProvider('nullCategoryScopeProvider')]
    public function testGoalWithoutCategoryCannotBeDuplicated(string $scope): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);

        $this->insertGoal($connection, $userId, $scope, null);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertGoal($connection, $userId, $scope, null);
    }

    public function testGoalOnTheSameCategoryCannotBeDuplicated(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);

        $this->insertGoal($connection, $userId, 'depense_categorie', $categoryId);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertGoal($connection, $userId, 'depense_categorie', $categoryId);
    }

    /**
     * Pendant du test précédent : l'unicité ne doit pas être trop large (RG-1).
     */
    public function testGoalsOnDistinctCategoriesAndUsersAreAllowed(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');

        $userId = $this->insertUser($connection);
        $this->insertGoal($connection, $userId, 'depense_categorie', $this->insertCategory($connection, $userId));
        $this->insertGoal($connection, $userId, 'depense_categorie', $this->insertCategory($connection, $userId));
        $this->insertGoal($connection, $userId, 'epargne', null);

        $otherUserId = $this->insertUser($connection);
        $this->insertGoal($connection, $otherUserId, 'epargne', null);

        self::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM goal'));
    }

    /**
     * F10 — la suppression du compte doit emporter ses données, en une requête.
     */
    public function testDeletingAUserCascadesToItsData(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');

        $userId = $this->insertUser($connection);
        $this->insertGoal($connection, $userId, 'epargne', null);
        $this->insertCategory($connection, $userId);

        $connection->executeStatement('DELETE FROM "user" WHERE id = ?', [$userId]);

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM goal'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM category'));
    }

    private function insertRecurrence(Connection $connection, string $userId, string $categoryId, int $dayOfMonth = 5): string
    {
        $id = Uuid::v7()->toRfc4122();

        $connection->executeStatement(
            'INSERT INTO recurrence (id, user_id, category_id, amount, label, day_of_month, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
            [$id, $userId, $categoryId, 75_000, 'Loyer', $dayOfMonth],
        );

        return $id;
    }

    private function insertTransaction(Connection $connection, string $userId, string $categoryId, ?string $recurrenceId = null): string
    {
        $id = Uuid::v7()->toRfc4122();

        $connection->executeStatement(
            'INSERT INTO transaction (id, user_id, category_id, recurrence_id, amount, label, date, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$id, $userId, $categoryId, $recurrenceId, 75_000, 'Loyer de mars'],
        );

        return $id;
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidDayProvider(): iterable
    {
        yield 'jour 0' => [0];
        yield 'jour 32' => [32];
    }

    /**
     * RG-5 — la base refuse un jour impossible, même si l'appli se trompe.
     */
    #[DataProvider('invalidDayProvider')]
    public function testRecurrenceDayOutOfRangeIsRefused(int $dayOfMonth): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);

        try {
            $this->insertRecurrence($connection, $userId, $categoryId, $dayOfMonth);
            self::fail(\sprintf('La base a accepté le jour %d.', $dayOfMonth));
        } catch (DriverException $exception) {
            // 23514 : violation d'un CHECK dans PostgreSQL.
            self::assertSame('23514', $exception->getSQLState());
        }
    }

    /**
     * Pendant du test précédent : le CHECK ne doit pas être trop strict.
     */
    public function testRecurrenceDayBoundsAreAccepted(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);

        $this->insertRecurrence($connection, $userId, $categoryId, 1);
        $this->insertRecurrence($connection, $userId, $categoryId, 31);

        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM recurrence'));
    }

    /**
     * RG-6 — supprimer une récurrence ne doit pas emporter l'historique déjà généré.
     */
    public function testDeletingARecurrenceKeepsItsOccurrences(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);
        $recurrenceId = $this->insertRecurrence($connection, $userId, $categoryId);
        $transactionId = $this->insertTransaction($connection, $userId, $categoryId, $recurrenceId);

        $connection->executeStatement('DELETE FROM recurrence WHERE id = ?', [$recurrenceId]);

        self::assertSame(
            [null],
            $connection->fetchFirstColumn('SELECT recurrence_id FROM transaction WHERE id = ?', [$transactionId]),
        );
    }

    /**
     * Filet de sécurité : l'appli archive une catégorie ciblée par un objectif, mais
     * si elle disparaît quand même, son objectif part avec elle (un plafond sans catégorie n'a pas de sens).
     */
    public function testDeletingACategoryDeletesItsGoal(): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);
        $this->insertGoal($connection, $userId, 'depense_categorie', $categoryId);
        $this->insertGoal($connection, $userId, 'depense_globale', null);

        $connection->executeStatement('DELETE FROM category WHERE id = ?', [$categoryId]);

        self::assertSame(['depense_globale'], $connection->fetchFirstColumn('SELECT type FROM goal'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function inconsistentGoalProvider(): iterable
    {
        yield 'portée « catégorie » sans catégorie' => ['depense_categorie', false];
        yield 'dépense globale avec une catégorie' => ['depense_globale', true];
        yield 'épargne avec une catégorie' => ['epargne', true];
    }

    /**
     * RG-10 — une catégorie si et seulement si la portée est « catégorie », même si l'appli se trompe.
     * Les combinaisons valides sont déjà insérées par les tests d'unicité ci-dessus.
     */
    #[DataProvider('inconsistentGoalProvider')]
    public function testGoalScopeAndCategoryMustMatch(string $scope, bool $withCategory): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $withCategory ? $this->insertCategory($connection, $userId) : null;

        try {
            $this->insertGoal($connection, $userId, $scope, $categoryId);
            self::fail(\sprintf('La base a accepté un objectif « %s » incohérent.', $scope));
        } catch (DriverException $exception) {
            // 23514 : violation d'un CHECK dans PostgreSQL.
            self::assertSame('23514', $exception->getSQLState());
        }
    }

    /**
     * @return iterable<string, array{\Closure(self, Connection, string, string): void}>
     */
    public static function categoryUsageProvider(): iterable
    {
        yield 'transaction' => [static function (self $test, Connection $connection, string $userId, string $categoryId): void {
            $test->insertTransaction($connection, $userId, $categoryId);
        }];
        yield 'récurrence' => [static function (self $test, Connection $connection, string $userId, string $categoryId): void {
            $test->insertRecurrence($connection, $userId, $categoryId);
        }];
    }

    /**
     * RG-4 — on n'efface jamais une catégorie utilisée : la base le refuse même si l'appli se trompe.
     *
     * @param \Closure(self, Connection, string, string): void $usage
     */
    #[DataProvider('categoryUsageProvider')]
    public function testUsedCategoryCannotBeDeleted(\Closure $usage): void
    {
        $connection = self::connection();
        $connection->executeStatement('DELETE FROM "user"');
        $userId = $this->insertUser($connection);
        $categoryId = $this->insertCategory($connection, $userId);
        $usage($this, $connection, $userId, $categoryId);

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $connection->executeStatement('DELETE FROM category WHERE id = ?', [$categoryId]);
    }
}
