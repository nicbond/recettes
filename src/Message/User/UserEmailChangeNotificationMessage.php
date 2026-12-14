<?php

declare(strict_types=1);

namespace App\Message\User;

final readonly class UserEmailChangeNotificationMessage
{
    public function __construct(public string $userId, public string $currentEmail, public string $newEmail)
    {
    }
}
