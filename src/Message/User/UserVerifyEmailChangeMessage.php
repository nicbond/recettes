<?php

declare(strict_types=1);

namespace App\Message\User;

final readonly class UserVerifyEmailChangeMessage
{
    public function __construct(public string $userId, public string $newEmail, public string $token)
    {
    }
}
