<?php

declare(strict_types=1);

namespace App\Entity;

use App\Interface\OwnedByUser;
use App\Interface\SoftDeletable;
use App\Repository\TransactionRepository;
use App\Trait\Timestampable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: TransactionRepository::class)]
#[ORM\Index(name: 'idx_tx_user_date', columns: ['user_id', 'date'], options: ['where' => '(deleted_at IS NULL)'])]
#[ORM\Index(name: 'idx_tx_user_category', columns: ['user_id', 'category_id'], options: ['where' => '(deleted_at IS NULL)'])]
#[ORM\Index(name: 'idx_tx_recurrence', columns: ['recurrence_id'])]
#[ORM\HasLifecycleCallbacks]
class Transaction implements OwnedByUser, SoftDeletable
{
    use Timestampable;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(inversedBy: 'transactions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull(message: 'transaction.category.not_null')]
    private ?Category $category = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Recurrence $recurrence = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'transaction.amount.not_null')]
    #[Assert\Positive(message: 'transaction.amount.positive')]
    #[Assert\LessThanOrEqual(value: 2147483647, message: 'transaction.amount.less_than_or_equal')]
    private ?int $amount = null;

    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Length(max: 120, maxMessage: 'transaction.label.length')]
    private ?string $label = null;

    #[ORM\Column(type: 'date_immutable')]
    #[Assert\NotNull(message: 'transaction.date.not_null')]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getRecurrence(): ?Recurrence
    {
        return $this->recurrence;
    }

    public function setRecurrence(?Recurrence $recurrence): static
    {
        $this->recurrence = $recurrence;

        return $this;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function setAmount(?int $amount): static
    {
        $this->amount = $amount;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(?\DateTimeImmutable $date): static
    {
        $this->date = $date;

        return $this;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): static
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }
}
