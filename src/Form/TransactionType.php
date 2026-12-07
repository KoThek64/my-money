<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Category;
use App\Entity\Transaction;
use App\Enum\MovementKindEnum;
use App\Repository\CategoryRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

class TransactionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('amount', AmountType::class, [
                'label' => 'transaction.form.amount',
                'invalid_message' => 'transaction.amount.invalid',
            ])
            ->add('label', null, [
                'label' => 'transaction.form.label',
                'required' => false,
                'constraints' => [new Callback(function (?string $label, ExecutionContextInterface $context): void {
                    $form = $context->getRoot();

                    if (!$form->has('repeatMonthly')) {
                        return;
                    }

                    if ($form->get('repeatMonthly')->getData() && null === $label) {
                        $context->buildViolation('recurrence.label.not_blank')->addViolation();
                    }
                })],
            ])
            ->add('date', null, [
                'label' => 'transaction.form.date',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
            ])
            ->add('category', EntityType::class, [
                'label' => 'transaction.form.category.label',
                'class' => Category::class,
                'choice_label' => 'name',
                'query_builder' => function (CategoryRepository $repository) use ($options): QueryBuilder {
                    $qb = $repository->createActiveQueryBuilder($options['type']);

                    $transaction = $options['data'] ?? null;
                    $current = $transaction?->getCategory();
                    if ($current instanceof Category) {
                        $qb->orWhere('c = :current')
                            ->setParameter('current', $current);
                    }

                    return $qb;
                },
                'placeholder' => 'transaction.form.category.placeholder',
            ]);

        if ($options['repeatable']) {
            $builder->add('repeatMonthly', CheckboxType::class, [
                'mapped' => false,
                'required' => false,
                'label' => 'recurrence.form.repeat_monthly.label',
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Transaction::class,
            'repeatable' => false,
        ]);
        $resolver->setRequired('type')->setAllowedTypes('type', MovementKindEnum::class);
    }
}
