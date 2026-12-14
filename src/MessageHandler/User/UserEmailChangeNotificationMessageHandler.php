<?php

declare(strict_types=1);

namespace App\MessageHandler\User;

use App\Entity\User\User;
use App\Message\User\UserEmailChangeNotificationMessage;
use App\Notification\NotificationFactory;
use App\Repository\User\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UserEmailChangeNotificationMessageHandler
{
    public function __construct(
        private LoggerInterface $logger,
        private UserRepository $userRepository,
        private NotificationFactory $notificationFactory,
    ) {
    }

    public function __invoke(UserEmailChangeNotificationMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);

        if (!$user instanceof User) {
            $this->logger->warning(
                'UserEmailChangeNotificationMessage: User not found.',
                ['userId' => $message->userId]
            );

            return;
        }

        $this->notificationFactory
            ->createForUser()
            ->sendToUserAtEmailAddress(
                $user,
                $message->currentEmail,
                'Alerte de sécurité : demande de changement d’adresse e-mail',
                'emails/user/user_email_change_notification.html.twig',
                ['newEmailAddress' => $message->newEmail]
            );

        $this->logger->info(
            'UserEmailChangeNotificationMessage: Security notification sent successfully.',
            ['userId' => $message->userId]
        );
    }
}
