<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\DTO\ContactDTO;
use App\Entity\User\User;
use App\Notification\EmailNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;

final class EmailNotificationTest extends TestCase
{
    private const string USER_EMAIL = 'user@example.com';
    private const string OTHER_EMAIL = 'other@example.com';
    private const string NEW_EMAIL = 'new-address@example.com';
    private const string SUBJECT = 'Un sujet';
    private const string TEMPLATE = 'emails/test.html.twig';

    private MailerInterface&MockObject $mailer;
    private EmailNotification $emailNotification;
    private ?TemplatedEmail $sentEmail = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailer = $this->createMock(MailerInterface::class);
        $this->emailNotification = new EmailNotification($this->mailer);
    }

    // ---------------------------------------------------------------------
    // Contact form
    // ---------------------------------------------------------------------

    /**
     * @throws TransportExceptionInterface
     */
    public function testSendEmail(): void
    {
        $this->mailer->expects(self::once())
            ->method('send');

        $data = new ContactDTO();
        $data->name = 'Nicolas';
        $data->email = 'nicolas@example.com';
        $data->service = 'contact@recettes.fr';
        $data->message = 'Message de test';

        $this->emailNotification->send($data);
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function testSendEmailWithNullServiceDoesNothing(): void
    {
        $this->mailer->expects(self::never())
            ->method('send');

        $data = new ContactDTO();
        $data->service = null;

        $this->emailNotification->send($data);
    }

    // ---------------------------------------------------------------------
    // User emails
    // ---------------------------------------------------------------------

    public function testSendToUserSendsToTheEmailAddressOfTheUser(): void
    {
        $user = $this->createUser();

        $this->expectOneEmailSent();

        $this->emailNotification->sendToUser(
            $user,
            self::SUBJECT,
            self::TEMPLATE,
            ['foo' => 'bar'],
        );

        $email = $this->sentEmail();

        self::assertSame([self::USER_EMAIL], $this->recipients($email));
        self::assertSame('noreply@recettes.fr', $email->getFrom()[0]->getAddress());
        self::assertSame(self::SUBJECT, $email->getSubject());
        self::assertSame(self::TEMPLATE, $email->getHtmlTemplate());
        self::assertEquals(['foo' => 'bar', 'user' => $user], $email->getContext());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function missingUserEmails(): iterable
    {
        yield 'never set' => [null];
        yield 'empty' => [''];
    }

    #[DataProvider('missingUserEmails')]
    public function testSendToUserThrowsWhenTheUserHasNoEmailAddress(?string $email): void
    {
        $user = new User();

        if (null !== $email) {
            $user->setEmail($email);
        }

        $this->mailer->expects(self::never())->method('send');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/email address is missing/');

        $this->emailNotification->sendToUser($user, self::SUBJECT, self::TEMPLATE);
    }

    public function testSendToUserAtEmailAddressSendsToTheGivenAddressOnly(): void
    {
        $user = $this->createUser();

        $this->expectOneEmailSent();

        $this->emailNotification->sendToUserAtEmailAddress(
            $user,
            self::OTHER_EMAIL,
            self::SUBJECT,
            self::TEMPLATE,
        );

        self::assertSame([self::OTHER_EMAIL], $this->recipients($this->sentEmail()));
    }

    public function testSendToUserAtEmailAddressTrimsTheAddress(): void
    {
        $this->expectOneEmailSent();

        $this->emailNotification->sendToUserAtEmailAddress(
            $this->createUser(),
            '  '.self::OTHER_EMAIL.'  ',
            self::SUBJECT,
            self::TEMPLATE,
        );

        self::assertSame([self::OTHER_EMAIL], $this->recipients($this->sentEmail()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
    }

    #[DataProvider('blankAddresses')]
    public function testSendToUserAtEmailAddressThrowsWhenTheAddressIsBlank(string $address): void
    {
        $this->mailer->expects(self::never())->method('send');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/email address is missing/');

        $this->emailNotification->sendToUserAtEmailAddress(
            $this->createUser(),
            $address,
            self::SUBJECT,
            self::TEMPLATE,
        );
    }

    public function testTheContextCannotOverrideTheUser(): void
    {
        $user = $this->createUser();

        $this->expectOneEmailSent();

        $this->emailNotification->sendToUserAtEmailAddress(
            $user,
            self::OTHER_EMAIL,
            self::SUBJECT,
            self::TEMPLATE,
            ['user' => 'not-a-user'],
        );

        self::assertSame($user, $this->sentEmail()->getContext()['user']);
    }

    public function testSendToUserAtNewEmailAddressSendsToTheNewAddressAndExposesItInTheContext(): void
    {
        $user = $this->createUser();

        $this->expectOneEmailSent();

        $this->emailNotification->sendToUserAtNewEmailAddress(
            $user,
            self::NEW_EMAIL,
            self::SUBJECT,
            self::TEMPLATE,
            ['signedUrl' => 'https://front.example.com/confirm'],
        );

        $email = $this->sentEmail();

        self::assertSame([self::NEW_EMAIL], $this->recipients($email));
        self::assertEquals(
            [
                'signedUrl' => 'https://front.example.com/confirm',
                'newEmailAddress' => self::NEW_EMAIL,
                'user' => $user,
            ],
            $email->getContext(),
        );
        self::assertSame(
            self::USER_EMAIL,
            $user->getEmail(),
            'Sending the email must not modify the current email address.',
        );
    }

    public function testSendToUserAtNewEmailAddressTrimsTheAddress(): void
    {
        $this->expectOneEmailSent();

        $this->emailNotification->sendToUserAtNewEmailAddress(
            $this->createUser(),
            '  '.self::NEW_EMAIL.' ',
            self::SUBJECT,
            self::TEMPLATE,
        );

        $email = $this->sentEmail();

        self::assertSame([self::NEW_EMAIL], $this->recipients($email));
        self::assertSame(self::NEW_EMAIL, $email->getContext()['newEmailAddress']);
    }

    #[DataProvider('blankAddresses')]
    public function testSendToUserAtNewEmailAddressThrowsWhenTheAddressIsBlank(string $address): void
    {
        $this->mailer->expects(self::never())->method('send');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/new email address is missing/');

        $this->emailNotification->sendToUserAtNewEmailAddress(
            $this->createUser(),
            $address,
            self::SUBJECT,
            self::TEMPLATE,
        );
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(self::USER_EMAIL);

        return $user;
    }

    private function expectOneEmailSent(): void
    {
        $this->mailer
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(
                function (mixed $message): void {
                    self::assertInstanceOf(TemplatedEmail::class, $message);

                    $this->sentEmail = $message;
                }
            );
    }

    private function sentEmail(): TemplatedEmail
    {
        self::assertInstanceOf(TemplatedEmail::class, $this->sentEmail);

        return $this->sentEmail;
    }

    /**
     * @return list<string>
     */
    private function recipients(TemplatedEmail $email): array
    {
        $recipients = [];

        foreach ($email->getTo() as $address) {
            $recipients[] = $address->getAddress();
        }

        return $recipients;
    }
}
