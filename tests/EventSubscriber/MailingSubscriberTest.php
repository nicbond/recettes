<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\User\User;
use App\Event\UserEmailChangeRequestEvent;
use App\EventSubscriber\MailingSubscriber;
use App\Message\User\UserEmailChangeNotificationMessage;
use App\Notification\EmailNotification;
use App\Notification\NotificationFactory;
use App\Notification\SmsNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class MailingSubscriberTest extends TestCase
{
    public function testSubscribesToUserEmailChangeRequestEvent(): void
    {
        $subscribedEvents = MailingSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(
            UserEmailChangeRequestEvent::class,
            $subscribedEvents,
        );

        self::assertSame(
            'onUserEmailChangeRequestEvent',
            $subscribedEvents[UserEmailChangeRequestEvent::class],
        );
    }

    public function testSendsConfirmationEmailAndDispatchesSecurityNotification(): void
    {
        $currentEmail = 'current-address@example.com';
        $newEmail = 'new-address@example.com';
        $signedUrl = 'https://front.example.com/verification-adresse-email?token=test';

        $user = new User();
        $user->setEmail($currentEmail);

        $event = new UserEmailChangeRequestEvent($user, $newEmail);
        $event->setSignatureUrl($signedUrl);

        $mailer = $this->createMock(MailerInterface::class);
        $sentEmails = [];

        $mailer
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(
                static function (mixed $message) use (&$sentEmails): void {
                    if ($message instanceof TemplatedEmail) {
                        $sentEmails[] = $message;
                    }
                }
            );

        $messageBus = $this->createMock(MessageBusInterface::class);
        $dispatchedMessages = [];

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(
                static function (object $message) use (&$dispatchedMessages): Envelope {
                    $dispatchedMessages[] = $message;

                    return new Envelope($message);
                }
            );

        $notificationFactory = new NotificationFactory(
            email: new EmailNotification($mailer),
            sms: $this->createStub(SmsNotification::class),
        );

        $subscriber = new MailingSubscriber($notificationFactory, $messageBus);

        $subscriber->onUserEmailChangeRequestEvent($event);

        // Only the confirmation email is sent synchronously.
        self::assertCount(1, $sentEmails);

        $confirmationEmail = $sentEmails[0];
        $confirmationRecipients = $confirmationEmail->getTo();

        self::assertCount(1, $confirmationRecipients);
        self::assertSame($newEmail, $confirmationRecipients[0]->getAddress());

        self::assertSame(
            'Confirmation de votre changement d’adresse e-mail',
            $confirmationEmail->getSubject(),
        );

        self::assertSame(
            'emails/user/user_email_change_confirmation.html.twig',
            $confirmationEmail->getHtmlTemplate(),
        );

        self::assertEquals(
            [
                'signedUrl' => $signedUrl,
                'newEmailAddress' => $newEmail,
                'user' => $user,
            ],
            $confirmationEmail->getContext(),
        );

        // Security notification is dispatched asynchronously.
        self::assertCount(1, $dispatchedMessages);

        $notificationMessage = $dispatchedMessages[0];

        self::assertInstanceOf(
            UserEmailChangeNotificationMessage::class,
            $notificationMessage,
        );

        self::assertSame((string) $user->getId(), $notificationMessage->userId);
        self::assertSame($currentEmail, $notificationMessage->currentEmail);
        self::assertSame($newEmail, $notificationMessage->newEmail);

        self::assertSame(
            $currentEmail,
            $user->getEmail(),
            'Dispatching the notification must not modify the current email address.',
        );
    }
}
