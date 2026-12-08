<?php

declare(strict_types=1);

namespace App\DTO\User;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ConsumerEmailChangeDTO
{
    #[Groups(['consumer:email:change'])]
    #[Assert\NotBlank(
        message: 'form.email.required',
        groups: ['consumer:email:change']
    )]
    #[Assert\Email(
        message: 'form.email.invalid',
        groups: ['consumer:email:change']
    )]
    #[Assert\Length(
        max: 180,
        maxMessage: 'form.email.length_max',
        groups: ['consumer:email:change']
    )]
    public string $newEmail = '';

    #[Groups(['consumer:email:change'])]
    #[Assert\NotBlank(
        message: 'form.password.required',
        groups: ['consumer:email:change']
    )]
    public string $currentPassword = '';
}
