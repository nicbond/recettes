<?php

declare(strict_types=1);

namespace App\Message\User;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('async-user-email-change')]
final readonly class UserVerifyEmailChangeMessage
{
    public function __construct(
        public string $userId,
        public string $newEmail,
        public string $token,
    ) {
    }
}
