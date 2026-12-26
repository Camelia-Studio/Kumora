<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

class RenameType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('newName', null, [
                'label' => 'Nouveau nom',
                'constraints' => [
                    new NotBlank(message: 'Le nom ne peut pas être vide.'),
                    // Un nom, jamais un chemin : sinon le renommage déplacerait l'élément ailleurs
                    new Regex(
                        pattern: '~[/\\\\\p{C}]|\.\.|^\.$~u',
                        message: 'Le nom ne peut contenir ni « / », ni « \ », ni « .. ».',
                        match: false,
                    ),
                ],
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'Renommer',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
        ]);
    }
}
