<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User\User;
use App\Event\ContactRequestEvent;
use App\Event\UserEmailChangeRequestEvent;
use App\Event\UserResetPasswordRequestEvent;
use App\Event\UserVerifyRequestEvent;
use App\Message\User\UserEmailChangeNotificationMessage;
use App\Notification\NotificationFactory;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

readonly class MailingSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private NotificationFactory $notificationFactory,
        private MessageBusInterface $messageBus,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ContactRequestEvent::class => 'onContactRequestEvent',
            UserVerifyRequestEvent::class => 'onUserVerifyRequestEvent',
            UserResetPasswordRequestEvent::class => 'onUserResetPasswordRequestEvent',
            UserEmailChangeRequestEvent::class => 'onUserEmailChangeRequestEvent',
        ];
    }

    public function onContactRequestEvent(ContactRequestEvent $event): void
    {
        $this->notificationFactory
            ->create('email')
            ->send($event->message->getContactDTO())
        ;
    }

    public function onUserVerifyRequestEvent(UserVerifyRequestEvent $event): void
    {
        $this->sendUserEmail(
            $event->user,
            'Confirmation de votre compte',
            'emails/user/user_account_confirmation.html.twig',
            ['signedUrl' => $event->getSignatureUrl()]
        );
    }

    public function onUserResetPasswordRequestEvent(UserResetPasswordRequestEvent $event): void
    {
        $this->sendUserEmail(
            $event->getUser(),
            'Demande de réinitialisation de mot de passe',
            'reset_password/email.html.twig',
            ['resetToken' => $event->getResetToken()]
        );
    }

    public function onUserEmailChangeRequestEvent(UserEmailChangeRequestEvent $event): void
    {
        $user = $event->user;
        $currentEmail = $user->getEmail();

        if (null === $currentEmail || '' === $currentEmail) {
            throw new \LogicException(sprintf('Unable to dispatch an email change notification for user "%s" because the current email address is missing.', $user->getId()?->toRfc4122() ?? 'unknown'));
        }

        // Send the confirmation email to the new address.
        $this->notificationFactory
            ->createForUser()
            ->sendToUserAtNewEmailAddress(
                $user,
                $event->newEmailAddress,
                'Confirmation de votre changement d’adresse e-mail',
                'emails/user/user_email_change_confirmation.html.twig',
                ['signedUrl' => $event->getSignatureUrl()]
            );

        // Dispatch the security notification to the current email address.
        $this->messageBus->dispatch(
            new UserEmailChangeNotificationMessage(
                (string) $user->getId(),
                $currentEmail,
                $event->newEmailAddress,
            )
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function sendUserEmail(
        User $user,
        string $subject,
        string $template,
        array $context,
    ): void {
        $this->notificationFactory
            ->createForUser()
            ->sendToUser($user, $subject, $template, $context);
    }
}
