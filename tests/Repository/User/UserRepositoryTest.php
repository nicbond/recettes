<?php

declare(strict_types=1);

namespace App\Tests\Repository\User;

use App\Entity\User\User as UserEntity;
use App\Repository\User\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UserRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private UserRepository $userRepository;

    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();

        $container = self::getContainer();

        $entityManager = $container->get(EntityManagerInterface::class);
        $userRepository = $container->get(UserRepository::class);

        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertInstanceOf(UserRepository::class, $userRepository);

        $this->entityManager = $entityManager;
        $this->userRepository = $userRepository;
    }

    public function testIsEmailUnavailableForAnotherUsersCurrentEmail(): void
    {
        $email = $this->uniqueEmail();

        $this->createPersistedUser($email);
        $user = $this->createPersistedUser($this->uniqueEmail());

        self::assertTrue($this->userRepository->isEmailUnavailableFor($email, $user));
    }

    public function testIsEmailUnavailableForAnotherUsersPendingEmail(): void
    {
        $pendingEmail = $this->uniqueEmail();

        $this->createPersistedUser(
            $this->uniqueEmail(),
            pendingEmail: $pendingEmail,
            tokenHash: hash('sha256', 'existing-token'),
            requestedAt: new \DateTimeImmutable('2026-12-01 10:00:00'),
        );

        $user = $this->createPersistedUser($this->uniqueEmail());

        self::assertTrue(
            $this->userRepository->isEmailUnavailableFor($pendingEmail, $user)
        );
    }

    public function testIsEmailUnavailableReturnsFalseForOwnEmailAddresses(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: hash('sha256', 'user-token'),
            requestedAt: new \DateTimeImmutable('2026-12-01 10:00:00'),
        );

        self::assertFalse(
            $this->userRepository->isEmailUnavailableFor($email, $user)
        );

        self::assertFalse(
            $this->userRepository->isEmailUnavailableFor($pendingEmail, $user)
        );
    }

    public function testClearEmailChangeRequestIfMatchesClearsRequest(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();
        $tokenHash = hash('sha256', 'email-change-token');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: $tokenHash,
            requestedAt: new \DateTimeImmutable('2026-12-01 10:00:00'),
        );

        $result = $this->userRepository->clearEmailChangeRequestIfMatches(
            $user,
            $pendingEmail,
            $tokenHash,
        );

        self::assertTrue($result);
        self::assertSame($email, $user->getEmail());
        self::assertNull($user->getPendingEmail());
        self::assertNull($user->getEmailChangeTokenHash());
        self::assertNull($user->getEmailChangeRequestedAt());
    }

    public function testClearEmailChangeRequestIfMatchesPreservesNewerRequest(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();

        $oldTokenHash = hash('sha256', 'old-token');
        $newTokenHash = hash('sha256', 'new-token');

        $requestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');

        $newRequestedAt = new \DateTimeImmutable('2026-12-01 10:05:00');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: $newTokenHash,
            requestedAt: $newRequestedAt,
        );

        $result = $this->userRepository->clearEmailChangeRequestIfMatches(
            $user,
            $pendingEmail,
            $oldTokenHash,
        );

        self::assertFalse($result);

        $reloadedUser = $this->reloadUser($user);

        self::assertSame($email, $reloadedUser->getEmail());
        self::assertSame($pendingEmail, $reloadedUser->getPendingEmail());
        self::assertSame($newTokenHash, $reloadedUser->getEmailChangeTokenHash());
        self::assertEquals($newRequestedAt, $reloadedUser->getEmailChangeRequestedAt());
        self::assertNotEquals($requestedAt, $reloadedUser->getEmailChangeRequestedAt());
    }

    public function testConfirmEmailChangeIfMatchesUpdatesEmailAndClearsRequest(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();
        $tokenHash = hash('sha256', 'email-change-token');
        $requestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: $tokenHash,
            requestedAt: $requestedAt,
        );

        $result = $this->userRepository->confirmEmailChangeIfMatches(
            $user,
            $pendingEmail,
            $tokenHash,
            $requestedAt,
        );

        self::assertTrue($result);
        self::assertSame($pendingEmail, $user->getEmail());
        self::assertNull($user->getPendingEmail());
        self::assertNull($user->getEmailChangeTokenHash());
        self::assertNull($user->getEmailChangeRequestedAt());
        self::assertNotNull($user->getUpdatedAt());
    }

    public function testConfirmEmailChangeIfMatchesRejectsOldToken(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();

        $newTokenHash = hash('sha256', 'new-token');
        $oldTokenHash = hash('sha256', 'old-token');

        $requestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: $newTokenHash,
            requestedAt: $requestedAt,
        );

        $result = $this->userRepository->confirmEmailChangeIfMatches(
            $user,
            $pendingEmail,
            $oldTokenHash,
            $requestedAt,
        );

        self::assertFalse($result);

        $reloadedUser = $this->reloadUser($user);

        self::assertSame($email, $reloadedUser->getEmail());
        self::assertSame($pendingEmail, $reloadedUser->getPendingEmail());
        self::assertSame($newTokenHash, $reloadedUser->getEmailChangeTokenHash());
    }

    public function testConfirmEmailChangeIfMatchesRejectsOldRequestDate(): void
    {
        $email = $this->uniqueEmail();
        $pendingEmail = $this->uniqueEmail();
        $tokenHash = hash('sha256', 'email-change-token');

        $requestedAt = new \DateTimeImmutable('2026-12-01 10:05:00');
        $oldRequestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $pendingEmail,
            tokenHash: $tokenHash,
            requestedAt: $requestedAt,
        );

        $result = $this->userRepository->confirmEmailChangeIfMatches(
            $user,
            $pendingEmail,
            $tokenHash,
            $oldRequestedAt,
        );

        self::assertFalse($result);

        $reloadedUser = $this->reloadUser($user);

        self::assertSame($email, $reloadedUser->getEmail());
        self::assertSame($pendingEmail, $reloadedUser->getPendingEmail());
        self::assertSame($tokenHash, $reloadedUser->getEmailChangeTokenHash());
        self::assertEquals($requestedAt, $reloadedUser->getEmailChangeRequestedAt());
    }

    public function testConfirmEmailChangeIfMatchesPreservesNewerRequest(): void
    {
        $email = $this->uniqueEmail();

        $oldPendingEmail = $this->uniqueEmail();
        $newPendingEmail = $this->uniqueEmail();

        $oldTokenHash = hash('sha256', 'old-token');
        $newTokenHash = hash('sha256', 'new-token');

        $oldRequestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');
        $newRequestedAt = new \DateTimeImmutable('2026-12-01 10:05:00');

        $user = $this->createPersistedUser(
            $email,
            pendingEmail: $newPendingEmail,
            tokenHash: $newTokenHash,
            requestedAt: $newRequestedAt,
        );

        $result = $this->userRepository->confirmEmailChangeIfMatches(
            $user,
            $oldPendingEmail,
            $oldTokenHash,
            $oldRequestedAt,
        );

        self::assertFalse($result);

        $reloadedUser = $this->reloadUser($user);

        self::assertSame($email, $reloadedUser->getEmail());
        self::assertSame($newPendingEmail, $reloadedUser->getPendingEmail());
        self::assertSame($newTokenHash, $reloadedUser->getEmailChangeTokenHash());
        self::assertEquals($newRequestedAt, $reloadedUser->getEmailChangeRequestedAt());
    }

    private function createPersistedUser(
        string $email,
        ?string $pendingEmail = null,
        ?string $tokenHash = null,
        ?\DateTimeImmutable $requestedAt = null,
    ): UserEntity {
        $user = new UserEntity();

        $user->setEmail($email);
        $user->setPassword('test-password-hash');
        $user->setCreatedAt(new \DateTime());
        $user->setUpdatedAt(new \DateTime());
        $user->setPendingEmail($pendingEmail);
        $user->setEmailChangeTokenHash($tokenHash);
        $user->setEmailChangeRequestedAt($requestedAt);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function reloadUser(UserEntity $user): UserEntity
    {
        $userId = $user->getId()
            ?? throw new \LogicException('The user must be persisted.');

        $reloadedUser = $this->userRepository->find($userId);

        if (!$reloadedUser instanceof UserEntity) {
            throw new \LogicException('The user could not be reloaded.');
        }

        return $reloadedUser;
    }

    private function uniqueEmail(): string
    {
        return sprintf('repository-test-%s@example.test', bin2hex(random_bytes(8)));
    }

    public function testConfirmEmailChangeIfMatchesThrowsWhenEmailIsAlreadyUsed(): void
    {
        $occupiedEmail = $this->uniqueEmail();
        $currentEmail = $this->uniqueEmail();
        $tokenHash = hash('sha256', 'email-change-token');
        $requestedAt = new \DateTimeImmutable('2026-12-01 10:00:00');

        $this->createPersistedUser($occupiedEmail);

        $user = $this->createPersistedUser(
            $currentEmail,
            pendingEmail: $occupiedEmail,
            tokenHash: $tokenHash,
            requestedAt: $requestedAt,
        );

        try {
            $this->userRepository->confirmEmailChangeIfMatches(
                $user,
                $occupiedEmail,
                $tokenHash,
                $requestedAt,
            );

            self::fail('Expected a unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            self::assertTrue($this->entityManager->isOpen());
        }

        $this->entityManager->clear();

        $reloadedUser = $this->userRepository->find($user->getId());

        self::assertInstanceOf(UserEntity::class, $reloadedUser);
        self::assertSame($currentEmail, $reloadedUser->getEmail());
        self::assertSame($occupiedEmail, $reloadedUser->getPendingEmail());
        self::assertSame($tokenHash, $reloadedUser->getEmailChangeTokenHash());
        self::assertEquals($requestedAt, $reloadedUser->getEmailChangeRequestedAt());
    }
}
