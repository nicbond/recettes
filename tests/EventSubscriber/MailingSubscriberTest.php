<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\User\User;
use App\Event\UserEmailChangeRequestEvent;
use App\EventSubscriber\MailingSubscriber;
use App\Notification\EmailNotification;
use App\Notification\NotificationFactory;
use App\Notification\SmsNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;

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

    public function testSendsEmailToNewEmailAddress(): void
    {
        $currentEmail = 'current-address@example.com';
        $newEmail = 'new-address@example.com';
        $signedUrl = 'https://front.example.com/verification-adresse-email?token=test';

        $user = new User();
        $user->setEmail($currentEmail);

        $event = new UserEmailChangeRequestEvent($user, $newEmail);
        $event->setSignatureUrl($signedUrl);

        $mailer = $this->createMock(MailerInterface::class);

        $sentEmail = null;

        $mailer
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(
                static function (mixed $message) use (&$sentEmail): void {
                    if ($message instanceof TemplatedEmail) {
                        $sentEmail = $message;
                    }
                }
            );

        $emailNotification = new EmailNotification($mailer);

        $notificationFactory = new NotificationFactory(
            email: $emailNotification,
            sms: $this->createStub(SmsNotification::class),
        );

        $subscriber = new MailingSubscriber($notificationFactory);

        $subscriber->onUserEmailChangeRequestEvent($event);

        self::assertInstanceOf(TemplatedEmail::class, $sentEmail);

        $recipients = $sentEmail->getTo();

        self::assertCount(1, $recipients);
        self::assertSame($newEmail, $recipients[0]->getAddress());

        self::assertSame(
            'Confirmation de votre changement d’adresse e-mail',
            $sentEmail->getSubject(),
        );

        self::assertSame(
            'emails/user/user_email_change_confirmation.html.twig',
            $sentEmail->getHtmlTemplate(),
        );

        self::assertSame(
            [
                'user' => $user,
                'signedUrl' => $signedUrl,
            ],
            $sentEmail->getContext(),
        );

        self::assertSame(
            $currentEmail,
            $user->getEmail(),
            'Sending the confirmation email must not modify the current email address.',
        );
    }
}
