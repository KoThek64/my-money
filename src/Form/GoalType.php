<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Category;
use App\Entity\Goal;
use App\Enum\GoalScopeEnum;
use App\Enum\MovementKindEnum;
use App\Repository\CategoryRepository;
use App\Repository\GoalRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class GoalType extends AbstractType
{
    public function __construct(
        private readonly GoalRepository $repository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('type', null, [
                'label' => 'goal.form.type',
            ])
            ->add('amount', AmountType::class, [
                'label' => 'goal.form.amount',
                'invalid_message' => 'goal.amount.invalid',
            ])
            ->add('category', EntityType::class, [
                'required' => false,
                'label' => 'goal.form.category.label',
                'class' => Category::class,
                'choice_label' => 'name',
                'query_builder' => fn (CategoryRepository $repository): QueryBuilder => $repository->createActiveQueryBuilder(MovementKindEnum::DEPENSE),
                'placeholder' => 'goal.form.category.placeholder',
                'constraints' => [new Callback(function (?Category $category, ExecutionContextInterface $context): void {
                    $form = $context->getRoot();
                    $type = $form->get('type')->getData();

                    $needsCategory = GoalScopeEnum::DEPENSE_CATEGORIE === $type;

                    if ($needsCategory && !$category instanceof Category) {
                        $context->buildViolation('goal.category.required')->addViolation();
                    } elseif (false === $needsCategory && $category instanceof Category) {
                        $context->buildViolation('goal.category.not_allowed')->addViolation();
                    }
                })],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Goal::class,
            'constraints' => [new Callback(function (Goal $goal, ExecutionContextInterface $context): void {
                $type = $goal->getType();

                if (!$type instanceof GoalScopeEnum) {
                    return;
                }

                if ($this->repository->existsForScope($type, $goal->getCategory())) {
                    $context->buildViolation('goal.type.unique')->addViolation();
                }
            })],
        ]);
    }
}
