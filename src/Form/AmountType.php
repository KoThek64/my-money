<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class AmountType extends AbstractType
{
    #[\Override]
    public function getParent(): string
    {
        return MoneyType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addViewTransformer(new CallbackTransformer(
            fn (?string $text): ?string => $text,
            function (?string $text): ?string {
                if (null === $text) {
                    return null;
                }

                if (preg_match('/[,.]\d{3,}/', $text)) {
                    throw new TransformationFailedException();
                }

                return $text;
            }
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'divisor' => 100,
            'input' => 'integer',
        ]);
    }
}
