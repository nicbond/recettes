<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\User;

use App\Entity\User\User;
use App\Message\User\UserEmailChangeNotificationMessage;
use App\MessageHandler\User\UserEmailChangeNotificationMessageHandler;
use App\Notification\EmailNotification;
use App\Notification\NotificationFactory;
use App\Notification\SmsNotification;
use App\Repository\User\UserRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;

final class UserEmailChangeNotificationMessageHandlerTest extends TestCase
{
    private const string USER_ID = '01900000-0000-7000-8000-000000000001';
    private const string CURRENT_EMAIL = 'current-address@example.com';
    private const string NEW_EMAIL = 'new-address@example.com';

    private UserRepository&MockObject $userRepository;
    private MailerInterface&MockObject $mailer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userRepository = $this->createMock(UserRepository::class);
        $this->mailer = $this->createMock(MailerInterface::class);
    }

    public function testDoesNothingWhenUserDoesNotExist(): void
    {
        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn(null);

        $this->mailer
            ->expects(self::never())
            ->method('send');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('warning')
            ->with(
                'UserEmailChangeNotificationMessage: User not found.',
                ['userId' => self::USER_ID],
            );
        $logger
            ->expects(self::never())
            ->method('info');

        ($this->createHandler($logger))($this->createMessage());
    }

    public function testSendsTheSecurityNotificationToTheAddressStoredInTheMessage(): void
    {
        // The change has already been confirmed: the entity holds the new address.
        $user = new User();
        $user->setEmail(self::NEW_EMAIL);

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $sentEmails = [];

        $this->mailer
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(
                static function (mixed $message) use (&$sentEmails): void {
                    self::assertInstanceOf(TemplatedEmail::class, $message);

                    $sentEmails[] = $message;
                }
            );

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('info')
            ->with(
                'UserEmailChangeNotificationMessage: Security notification sent successfully.',
                ['userId' => self::USER_ID],
            );
        $logger
            ->expects(self::never())
            ->method('warning');

        ($this->createHandler($logger))($this->createMessage());

        self::assertCount(1, $sentEmails);

        $email = $sentEmails[0];

        $recipients = array_map(
            static fn ($address): string => $address->getAddress(),
            $email->getTo(),
        );

        self::assertSame([self::CURRENT_EMAIL], $recipients);
        self::assertSame(
            'Alerte de sécurité : demande de changement d’adresse e-mail',
            $email->getSubject(),
        );
        self::assertSame(
            'emails/user/user_email_change_notification.html.twig',
            $email->getHtmlTemplate(),
        );
        self::assertEquals(
            [
                'newEmailAddress' => self::NEW_EMAIL,
                'user' => $user,
            ],
            $email->getContext(),
        );
    }

    public function testPropagatesDeliveryFailuresSoMessengerCanRetry(): void
    {
        $user = new User();
        $user->setEmail(self::CURRENT_EMAIL);

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->mailer
            ->expects(self::once())
            ->method('send')
            ->willThrowException(new TransportException('SMTP unavailable.'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::never())
            ->method('info');

        $this->expectException(TransportException::class);

        ($this->createHandler($logger))($this->createMessage());
    }

    private function createHandler(LoggerInterface $logger): UserEmailChangeNotificationMessageHandler
    {
        return new UserEmailChangeNotificationMessageHandler(
            $logger,
            $this->userRepository,
            new NotificationFactory(
                email: new EmailNotification($this->mailer),
                sms: $this->createStub(SmsNotification::class),
            ),
        );
    }

    private function createMessage(): UserEmailChangeNotificationMessage
    {
        return new UserEmailChangeNotificationMessage(
            self::USER_ID,
            self::CURRENT_EMAIL,
            self::NEW_EMAIL,
        );
    }
}
