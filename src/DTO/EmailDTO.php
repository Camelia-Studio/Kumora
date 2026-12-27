<?php

declare(strict_types=1);

namespace App\DTO;

use App\Entity\User;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['email'], message: 'Un compte existe déjà avec cet email', entityClass: User::class)]
class EmailDTO
{
    #[Assert\NotBlank(message: 'Merci de renseigner une adresse email')]
    #[Assert\Email(message: 'Cette adresse email n\'est pas valide', mode: Assert\Email::VALIDATION_MODE_STRICT)]
    public string $email;
    public string $password;
}
