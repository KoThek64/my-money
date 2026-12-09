<?php

declare(strict_types=1);

namespace App\Tests\Integration\Goal;

use App\Doctrine\Filter\OwnerFilter;
use App\Entity\Category;
use App\Entity\Goal;
use App\Entity\User;
use App\Enum\GoalScopeEnum;
use App\Enum\MovementKindEnum;
use App\Model\GoalList;
use App\Service\Goal\GoalListService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * F04 / RG-10 — liste des objectifs : global, par catégorie (triés par nom), épargne.
 */
final class GoalListServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private GoalListService $service;

    private User $alice;

    protected function setUp(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        /** @var GoalListService $service */
        $service = self::getContainer()->get(GoalListService::class);
        $this->service = $service;

        $this->entityManager->getConnection()->executeStatement('DELETE FROM "user"');

        $this->alice = $this->user('alice@my-money.test');

        // Comme OwnerFilterListener à chaque requête : seules les données d'Alice sont visibles.
        $this->entityManager->getFilters()
            ->enable(OwnerFilter::NAME)
            ->setParameter(OwnerFilter::PARAMETER, $this->alice->getId(), UuidType::NAME);
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email)->setPassword('irrelevant');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function category(string $name, ?User $owner = null, bool $archived = false): Category
    {
        $category = new Category();
        $category->setName($name)
            ->setType(MovementKindEnum::DEPENSE)
            ->setColor('#000000')
            ->setIcon('tabler:tag')
            ->setUser($owner ?? $this->alice);
        if ($archived) {
            $category->setArchivedAt(new \DateTimeImmutable('2026-09-01 10:00:00'));
        }
        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    private function goal(GoalScopeEnum $type, int $amount, ?Category $category = null, ?User $owner = null): void
    {
        $this->entityManager->persist(new Goal()
            ->setUser($owner ?? $this->alice)
            ->setType($type)
            ->setCategory($category)
            ->setAmount($amount));
        $this->entityManager->flush();
    }

    private function list(): GoalList
    {
        // Le service doit relire la base, pas les entités gardées en mémoire.
        $this->entityManager->clear();

        return $this->service->list();
    }

    /**
     * @return list<string|null>
     */
    private function categoryNames(GoalList $list): array
    {
        return array_map(static fn (Goal $goal): ?string => $goal->getCategory()?->getName(), $list->categories);
    }

    /**
     * RG-10 — optionnels : sans objectif, rien à afficher.
     */
    public function testEmptyAccountHasNoGoal(): void
    {
        $list = $this->list();

        self::assertNull($list->global);
        self::assertSame([], $list->categories);
        self::assertNull($list->savings);
    }

    public function testGoalsAreGroupedByScope(): void
    {
        $this->goal(GoalScopeEnum::EPARGNE, 60000);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 6000, $this->category('Restaurant'));
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 180000);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 20000, $this->category('Courses'));
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 8000, $this->category('Loisirs'));

        $list = $this->list();

        self::assertSame(180000, $list->global?->getAmount());
        self::assertSame(['Courses', 'Loisirs', 'Restaurant'], $this->categoryNames($list));
        self::assertSame(60000, $list->savings?->getAmount());
    }

    /**
     * Choix 15 — l'objectif d'une catégorie archivée reste visible : on peut le supprimer.
     */
    public function testArchivedCategoryGoalIsStillListed(): void
    {
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 5000, $this->category('Ancienne salle de sport', archived: true));

        self::assertSame(['Ancienne salle de sport'], $this->categoryNames($this->list()));
    }

    /**
     * RG-1 — les objectifs de Bob n'apparaissent pas.
     */
    public function testOtherAccountsGoalsStayOut(): void
    {
        $bob = $this->user('bob@my-money.test');
        $this->goal(GoalScopeEnum::DEPENSE_GLOBALE, 99900, owner: $bob);
        $this->goal(GoalScopeEnum::DEPENSE_CATEGORIE, 99900, $this->category('Courses de Bob', $bob), $bob);
        $this->goal(GoalScopeEnum::EPARGNE, 99900, owner: $bob);

        $list = $this->list();

        self::assertNull($list->global);
        self::assertSame([], $list->categories);
        self::assertNull($list->savings);
    }
}
