<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\User;

use App\Entity\User\User;
use App\Event\UserEmailChangeRequestEvent;
use App\Message\User\UserVerifyEmailChangeMessage;
use App\MessageHandler\User\UserVerifyEmailChangeMessageHandler;
use App\Repository\User\UserRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final class UserVerifyEmailChangeMessageHandlerTest extends TestCase
{
    private const string USER_ID = '01900000-0000-7000-8000-000000000001';
    private const string PENDING_EMAIL = 'new-address@example.com';
    private const string TOKEN = 'email-change-token';
    private const int EMAIL_VERIFICATION_LIFETIME = 86400;

    private LoggerInterface $logger;
    private UserRepository&MockObject $userRepository;
    private EventDispatcherInterface&MockObject $dispatcher;
    private VerifyEmailHelperInterface&MockObject $verifyEmailHelper;
    private UserVerifyEmailChangeMessageHandler $handler;
    private Uuid $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = Uuid::fromString(self::USER_ID);

        $this->logger = $this->createStub(LoggerInterface::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->verifyEmailHelper = $this->createMock(VerifyEmailHelperInterface::class);

        $this->handler = new UserVerifyEmailChangeMessageHandler(
            $this->logger,
            $this->userRepository,
            $this->dispatcher,
            $this->verifyEmailHelper,
            'https://front.example.com',
            self::EMAIL_VERIFICATION_LIFETIME,
        );
    }

    public function testDoesNothingWhenUserDoesNotExist(): void
    {
        $message = $this->createMessage();

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn(null);

        $this->verifyEmailHelper
            ->expects(self::never())
            ->method('generateSignature');

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        ($this->handler)($message);
    }

    public function testDoesNothingWhenRequestNoLongerMatchesMessage(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            hash('sha256', self::TOKEN),
            new \DateTimeImmutable('-10 minutes'),
        );

        $message = $this->createMessage('old-address@example.com');

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->verifyEmailHelper
            ->expects(self::never())
            ->method('generateSignature');

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        ($this->handler)($message);
    }

    public function testDoesNothingWhenEmailChangeTokenIsInvalid(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            hash('sha256', 'another-token'),
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->verifyEmailHelper
            ->expects(self::never())
            ->method('generateSignature');

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        ($this->handler)($this->createMessage());
    }

    public function testClearsRequestWhenItHasExpired(): void
    {
        $tokenHash = hash('sha256', self::TOKEN);

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            new \DateTimeImmutable('-2 days'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->userRepository
            ->expects(self::once())
            ->method('clearEmailChangeRequestIfMatches')
            ->with($user, self::PENDING_EMAIL, $tokenHash)
            ->willReturn(true);

        $this->verifyEmailHelper
            ->expects(self::never())
            ->method('generateSignature');

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        ($this->handler)($this->createMessage());
    }

    public function testDispatchesEmailChangeRequestForValidRequest(): void
    {
        $requestedAt = new \DateTimeImmutable('-10 minutes');
        $tokenHash = hash('sha256', self::TOKEN);

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            $requestedAt,
        );

        $message = $this->createMessage();

        $queryString = http_build_query([
            'id' => self::USER_ID,
            'emailChangeToken' => self::TOKEN,
            'token' => 'signed-bundle-token',
            'expires' => time() + self::EMAIL_VERIFICATION_LIFETIME,
            'signature' => 'test-signature',
        ]);

        $signedUrl = sprintf(
            'https://api.example.com/api/users/confirm-email-change?%s',
            $queryString,
        );

        $signatureComponents = new VerifyEmailSignatureComponents(
            new \DateTimeImmutable('+24 hours'),
            $signedUrl,
            time(),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->verifyEmailHelper
            ->expects(self::once())
            ->method('generateSignature')
            ->with(
                'app_confirm_user_email_change',
                self::USER_ID,
                self::PENDING_EMAIL,
                [
                    'id' => self::USER_ID,
                    'emailChangeToken' => self::TOKEN,
                ]
            )
            ->willReturn($signatureComponents);

        $dispatchedEvent = null;

        $this->dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(
                static function (object $event) use (&$dispatchedEvent): object {
                    $dispatchedEvent = $event;

                    return $event;
                }
            );

        ($this->handler)($message);

        self::assertInstanceOf(UserEmailChangeRequestEvent::class, $dispatchedEvent);
        self::assertSame($user, $dispatchedEvent->user);
        self::assertSame(self::PENDING_EMAIL, $dispatchedEvent->newEmailAddress);

        self::assertSame(
            'https://front.example.com/verification-adresse-email?'.$queryString,
            $dispatchedEvent->getSignatureUrl(),
        );
    }

    public function testThrowsWhenGeneratedUrlHasNoQueryString(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            hash('sha256', self::TOKEN),
            new \DateTimeImmutable('-10 minutes'),
        );

        $signatureComponents = new VerifyEmailSignatureComponents(
            new \DateTimeImmutable('+24 hours'),
            'https://api.example.com/confirmation',
            time(),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->verifyEmailHelper
            ->expects(self::once())
            ->method('generateSignature')
            ->willReturn($signatureComponents);

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to generate email change confirmation URL.');

        ($this->handler)($this->createMessage());
    }

    public function testDoesNothingWhenEmailChangeRequestIsIncomplete(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            null,
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with(self::USER_ID)
            ->willReturn($user);

        $this->verifyEmailHelper
            ->expects(self::never())
            ->method('generateSignature');

        $this->dispatcher
            ->expects(self::never())
            ->method('dispatch');

        ($this->handler)($this->createMessage());
    }

    private function createUser(?string $pendingEmail, ?string $tokenHash, ?\DateTimeImmutable $requestedAt): User
    {
        $user = $this->createStub(User::class);

        $user->method('getId')->willReturn($this->userId);
        $user->method('getPendingEmail')->willReturn($pendingEmail);
        $user->method('getEmailChangeTokenHash')->willReturn($tokenHash);
        $user->method('getEmailChangeRequestedAt')->willReturn($requestedAt);

        return $user;
    }

    private function createMessage(string $newEmail = self::PENDING_EMAIL): UserVerifyEmailChangeMessage
    {
        return new UserVerifyEmailChangeMessage(
            self::USER_ID,
            $newEmail,
            self::TOKEN,
        );
    }
}
