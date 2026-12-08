<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\Api\UserEmailChangeConfirmationController;
use App\Entity\User\User;
use App\Repository\User\UserRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\InvalidSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final class UserEmailChangeConfirmationControllerTest extends TestCase
{
    private const string PENDING_EMAIL = 'new-address@example.com';
    private const string TOKEN = 'email-change-token';

    private UserRepository&MockObject $userRepository;
    private FakeVerifyEmailHelper $verifyEmailHelper;
    private UserEmailChangeConfirmationController $controller;
    private Uuid $userId;

    protected function setUp(): void
    {
        $this->userId = Uuid::fromString('01900000-0000-7000-8000-000000000001');

        $this->userRepository = $this->createMock(UserRepository::class);
        $this->verifyEmailHelper = new FakeVerifyEmailHelper();

        $this->controller = new UserEmailChangeConfirmationController(
            $this->userRepository,
            $this->verifyEmailHelper,
            86400,
        );
    }

    public function testIndexReturnsBadRequestWhenUserDoesNotExist(): void
    {
        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with($this->userId)
            ->willReturn(null);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertCount(0, $this->verifyEmailHelper->validatedCalls);
    }

    public function testIndexReturnsBadRequestWhenNoEmailChangeRequestExists(): void
    {
        $user = $this->createUser(
            null,
            hash('sha256', self::TOKEN),
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->with($this->userId)
            ->willReturn($user);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertCount(0, $this->verifyEmailHelper->validatedCalls);
    }

    public function testIndexReturnsBadRequestWhenEmailChangeTokenIsInvalid(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            hash('sha256', self::TOKEN),
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->userRepository
            ->expects(self::never())
            ->method('confirmEmailChangeIfMatches');

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest('invalid-token')
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertCount(0, $this->verifyEmailHelper->validatedCalls);
    }

    public function testIndexReturnsBadRequestWhenSignatureIsInvalid(): void
    {
        $user = $this->createUser(
            self::PENDING_EMAIL,
            hash('sha256', self::TOKEN),
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->verifyEmailHelper->validationException = new InvalidSignatureException();

        $this->userRepository
            ->expects(self::never())
            ->method('confirmEmailChangeIfMatches');

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertCount(1, $this->verifyEmailHelper->validatedCalls);
    }

    public function testIndexClearsRequestWhenSignatureHasExpired(): void
    {
        $tokenHash = hash('sha256', self::TOKEN);

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->verifyEmailHelper->validationException = new ExpiredSignatureException();

        $this->userRepository
            ->expects(self::once())
            ->method('clearEmailChangeRequestIfMatches')
            ->with($user, self::PENDING_EMAIL, $tokenHash)
            ->willReturn(true);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testIndexClearsRequestWhenEmailChangeRequestHasExpired(): void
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
            ->willReturn($user);

        $this->userRepository
            ->expects(self::once())
            ->method('clearEmailChangeRequestIfMatches')
            ->with($user, self::PENDING_EMAIL, $tokenHash)
            ->willReturn(true);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testIndexClearsRequestWhenNewEmailIsNoLongerAvailable(): void
    {
        $tokenHash = hash('sha256', self::TOKEN);

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            new \DateTimeImmutable('-10 minutes'),
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->with(self::PENDING_EMAIL, $user)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::once())
            ->method('clearEmailChangeRequestIfMatches')
            ->with($user, self::PENDING_EMAIL, $tokenHash)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::never())
            ->method('confirmEmailChangeIfMatches');

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testIndexConfirmsEmailChangeSuccessfully(): void
    {
        $tokenHash = hash('sha256', self::TOKEN);
        $requestedAt = new \DateTimeImmutable('-10 minutes');

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            $requestedAt,
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->with(self::PENDING_EMAIL, $user)
            ->willReturn(false);

        $this->userRepository
            ->expects(self::once())
            ->method('confirmEmailChangeIfMatches')
            ->with(
                $user,
                self::PENDING_EMAIL,
                $tokenHash,
                $requestedAt,
            )
            ->willReturn(true);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        self::assertCount(1, $this->verifyEmailHelper->validatedCalls);
        self::assertSame(
            (string) $this->userId,
            $this->verifyEmailHelper->validatedCalls[0]['userId']
        );
        self::assertSame(
            self::PENDING_EMAIL,
            $this->verifyEmailHelper->validatedCalls[0]['userEmail']
        );
    }

    public function testIndexReturnsBadRequestWhenRequestChangesBeforeConfirmation(): void
    {
        $tokenHash = hash('sha256', self::TOKEN);
        $requestedAt = new \DateTimeImmutable('-10 minutes');

        $user = $this->createUser(
            self::PENDING_EMAIL,
            $tokenHash,
            $requestedAt,
        );

        $this->userRepository
            ->expects(self::once())
            ->method('find')
            ->willReturn($user);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->willReturn(false);

        $this->userRepository
            ->expects(self::once())
            ->method('confirmEmailChangeIfMatches')
            ->with(
                $user,
                self::PENDING_EMAIL,
                $tokenHash,
                $requestedAt,
            )
            ->willReturn(false);

        $response = $this->controller->__invoke(
            $this->userId,
            $this->createRequest()
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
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

    private function createRequest(?string $emailChangeToken = self::TOKEN): Request
    {
        return Request::create(
            '/api/users/confirm-email-change?'.http_build_query([
                'id' => (string) $this->userId,
                'emailChangeToken' => $emailChangeToken,
                'token' => 'bundle-token',
                'expires' => time() + 3600,
                'signature' => 'test-signature',
            ]),
            'POST',
        );
    }
}

/**
 * Test double for the VerifyEmailHelperInterface.
 *
 * The real helper implements validateEmailConfirmationFromRequest()
 * in addition to the methods declared directly by the interface.
 */
final class FakeVerifyEmailHelper implements VerifyEmailHelperInterface
{
    public ?VerifyEmailExceptionInterface $validationException = null;

    /**
     * @var list<array{request: Request, userId: string, userEmail: string}>
     */
    public array $validatedCalls = [];

    /**
     * @param array<string, mixed> $extraParams
     */
    public function generateSignature(
        string $routeName,
        string $userId,
        string $userEmail,
        array $extraParams = [],
    ): VerifyEmailSignatureComponents {
        throw new \LogicException('Signature generation is not used in these tests.');
    }

    public function validateEmailConfirmation(string $signedUrl, string $userId, string $userEmail): void
    {
        throw new \LogicException('Legacy signature validation is not used in these tests.');
    }

    public function validateEmailConfirmationFromRequest(Request $request, string $userId, string $userEmail): void
    {
        $this->validatedCalls[] = [
            'request' => $request,
            'userId' => $userId,
            'userEmail' => $userEmail,
        ];

        if (null !== $this->validationException) {
            throw $this->validationException;
        }
    }
}
