<?php

declare(strict_types=1);

namespace App\Tests\State\User;

use ApiPlatform\Metadata\Patch;
use App\DTO\User\ConsumerEmailChangeDTO;
use App\Entity\User\Consumer;
use App\Message\User\UserVerifyEmailChangeMessage;
use App\Repository\User\ConsumerRepository;
use App\Repository\User\UserRepository;
use App\State\User\ConsumerEmailChangeProcessor;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ConsumerEmailChangeProcessorTest extends TestCase
{
    private const string CURRENT_EMAIL = 'current@example.com';
    private const string NEW_EMAIL = 'new-address@example.com';
    private const string CURRENT_PASSWORD = 'CurrentPassword123!';

    private ConsumerRepository&MockObject $consumerRepository;
    private UserRepository&MockObject $userRepository;
    private UserPasswordHasherInterface&MockObject $passwordHasher;
    private MessageBusInterface&MockObject $messageBus;
    private TranslatorInterface $translator;
    private LoggerInterface $logger;

    private ConsumerEmailChangeProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->consumerRepository = $this->createMock(ConsumerRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->logger = $this->createStub(LoggerInterface::class);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator
            ->method('trans')
            ->willReturn('Current password is invalid.');

        $this->translator = $translator;

        $this->processor = new ConsumerEmailChangeProcessor(
            $this->consumerRepository,
            $this->userRepository,
            $this->passwordHasher,
            $this->messageBus,
            $this->translator,
            $this->logger,
        );
    }

    public function testProcessThrowsExceptionWhenCurrentPasswordIsInvalid(): void
    {
        $consumer = $this->createConsumer();

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(false);

        $this->userRepository
            ->expects(self::never())
            ->method('isEmailUnavailableFor');

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Current password is invalid.');

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );
    }

    public function testProcessThrowsExceptionWhenPreviousDataIsNotConsumer(): void
    {
        $this->consumerRepository
            ->expects(self::never())
            ->method('find');

        $this->passwordHasher
            ->expects(self::never())
            ->method('isPasswordValid');

        $this->userRepository
            ->expects(self::never())
            ->method('isEmailUnavailableFor');

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The authenticated consumer could not be retrieved.');

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
        );
    }

    public function testProcessThrowsExceptionWhenCurrentEmailIsMissing(): void
    {
        $consumer = $this->createConsumer(null);

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::never())
            ->method('isEmailUnavailableFor');

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The authenticated consumer has no email address.');

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );
    }

    public function testProcessDoesNothingWhenNewEmailIsIdenticalToCurrentEmail(): void
    {
        $consumer = $this->createConsumer();

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::never())
            ->method('isEmailUnavailableFor');

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $result = $this->processor->process(
            $this->createDTO('CURRENT@example.com'),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );

        self::assertNull($result);
    }

    public function testProcessThrowsExceptionWhenNewEmailIsUnavailable(): void
    {
        $consumer = $this->createConsumer();

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->with(self::NEW_EMAIL, $consumer)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(ConflictHttpException::class);

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );
    }

    public function testProcessPersistsRequestAndDispatchesMessage(): void
    {
        $consumer = $this->createConsumer();

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->with(self::NEW_EMAIL, $consumer)
            ->willReturn(false);

        $this->userRepository
            ->expects(self::once())
            ->method('save')
            ->with($consumer, true);

        /** @var UserVerifyEmailChangeMessage|null $dispatchedMessage */
        $dispatchedMessage = null;

        $this->messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(
                static function (
                    object $message,
                    array $stamps = [],
                ) use (&$dispatchedMessage): Envelope {
                    self::assertInstanceOf(UserVerifyEmailChangeMessage::class, $message);

                    $dispatchedMessage = $message;

                    return new Envelope($message, $stamps);
                },
            );

        $result = $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );

        self::assertNull($result);

        self::assertSame(self::NEW_EMAIL, $consumer->getPendingEmail());
        self::assertNotNull($consumer->getEmailChangeTokenHash());
        self::assertNotNull($consumer->getEmailChangeRequestedAt());

        self::assertNotNull($dispatchedMessage);

        self::assertSame((string) $consumer->getId(), $dispatchedMessage->userId);
        self::assertSame(self::NEW_EMAIL, $dispatchedMessage->newEmail);
        self::assertSame(
            hash('sha256', $dispatchedMessage->token),
            $consumer->getEmailChangeTokenHash(),
        );
    }

    public function testProcessDoesNotDispatchMessageWhenUniqueConstraintViolationOccurs(): void
    {
        $consumer = $this->createConsumer();

        $this->expectConsumerReload($consumer);

        $this->passwordHasher
            ->expects(self::once())
            ->method('isPasswordValid')
            ->with($consumer, self::CURRENT_PASSWORD)
            ->willReturn(true);

        $this->userRepository
            ->expects(self::once())
            ->method('isEmailUnavailableFor')
            ->with(self::NEW_EMAIL, $consumer)
            ->willReturn(false);

        $this->userRepository
            ->expects(self::once())
            ->method('save')
            ->with($consumer, true)
            ->willThrowException($this->createUniqueConstraintViolationException());

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(ConflictHttpException::class);

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );
    }

    public function testProcessThrowsExceptionWhenConsumerCannotBeReloaded(): void
    {
        $consumer = $this->createConsumer();

        $this->consumerRepository
            ->expects(self::once())
            ->method('find')
            ->with($consumer->getId())
            ->willReturn(null);

        $this->passwordHasher
            ->expects(self::never())
            ->method('isPasswordValid');

        $this->userRepository
            ->expects(self::never())
            ->method('save');

        $this->messageBus
            ->expects(self::never())
            ->method('dispatch');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The authenticated consumer could not be found.');

        $this->processor->process(
            $this->createDTO(),
            new Patch(),
            [],
            ['previous_data' => $consumer],
        );
    }

    private function expectConsumerReload(Consumer $consumer): void
    {
        $this->consumerRepository
            ->expects(self::once())
            ->method('find')
            ->with($consumer->getId())
            ->willReturn($consumer);
    }

    private function createConsumer(?string $email = self::CURRENT_EMAIL): Consumer
    {
        $id = Uuid::fromString('01900000-0000-7000-8000-000000000001');

        $consumer = new class($id) extends Consumer {
            public function __construct(private readonly Uuid $testId)
            {
            }

            public function getId(): Uuid
            {
                return $this->testId;
            }
        };

        if (null !== $email) {
            $consumer->setEmail($email);
        }

        return $consumer;
    }

    private function createDTO(string $newEmail = self::NEW_EMAIL): ConsumerEmailChangeDTO
    {
        $dto = new ConsumerEmailChangeDTO();
        $dto->newEmail = $newEmail;
        $dto->currentPassword = self::CURRENT_PASSWORD;

        return $dto;
    }

    private function createUniqueConstraintViolationException(): UniqueConstraintViolationException
    {
        $driverException = new class('Unique constraint violation.', 1062) extends \RuntimeException implements DriverException {
            public function getSQLState(): string
            {
                return '23000';
            }
        };

        return new UniqueConstraintViolationException($driverException, null);
    }
}
