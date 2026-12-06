<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Category;
use App\Entity\Recurrence;
use App\Enum\MovementKindEnum;
use App\Repository\CategoryRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class RecurrenceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('amount', AmountType::class, [
                'label' => 'recurrence.form.amount',
                'invalid_message' => 'recurrence.amount.invalid',
            ])
            ->add('label', TextType::class, [
                'label' => 'recurrence.form.label',
            ])
            ->add('dayOfMonth', IntegerType::class, [
                'label' => 'recurrence.form.day_of_month.label',
                'invalid_message' => 'recurrence.day_of_month.form.invalid_message',
            ])
            ->add('category', EntityType::class, [
                'label' => 'recurrence.form.category.label',
                'class' => Category::class,
                'choice_label' => 'name',
                'query_builder' => function (CategoryRepository $repository) use ($options): QueryBuilder {
                    $qb = $repository->createActiveQueryBuilder($options['type']);

                    $recurrence = $options['data'] ?? null;
                    $current = $recurrence?->getCategory();
                    if ($current instanceof Category) {
                        $qb->orWhere('c = :current')
                            ->setParameter('current', $current);
                    }

                    return $qb;
                },
                'placeholder' => 'recurrence.form.category.placeholder',
            ]);

        $builder->get('dayOfMonth')->addViewTransformer(new CallbackTransformer(
            fn (?string $text): ?string => $text,
            function (?string $text): ?string {
                if (null === $text) {
                    return null;
                }

                if (preg_match('/[,.]/', $text)) {
                    throw new TransformationFailedException();
                }

                return $text;
            }
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Recurrence::class,
        ]);
        $resolver->setRequired('type')->setAllowedTypes('type', MovementKindEnum::class);
    }
}
