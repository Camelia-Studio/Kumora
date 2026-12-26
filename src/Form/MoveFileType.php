<?php

declare(strict_types=1);

namespace App\Form;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class MoveFileType extends AbstractType
{
    /**
     * @throws FilesystemException
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('path', TextType::class, [
                'label' => 'Nouveau chemin',
                'attr' => [
                    'placeholder' => 'Saisissez le nouveau chemin',
                    'autocomplete' => 'off',
                    'data-controller' => 'path-suggestions',
                    'data-path-suggestions-url-value' => $options['suggestions_url'],
                ],
            ])
            ->add('submit', SubmitType::class, [
                'label' => 'Déplacer',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('suggestions_url');
        $resolver->setAllowedTypes('suggestions_url', 'string');
    }
}
