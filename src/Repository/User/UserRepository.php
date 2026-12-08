<?php

namespace App\Repository\User;

use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->save($user, true);
    }

    public function findOneByConfirmationToken(string $token): ?User
    {
        return $this->findOneBy([
            'confirmationToken' => $token,
            'isVerified' => false,
        ]);
    }

    /**
     * @throws NonUniqueResultException
     */
    public function findOneByIdAndConfirmationTokenNotNull(Uuid $userId): ?User
    {
        return $this->createQueryBuilder('u')
            ->where('u.id = :id')
            ->andWhere('u.confirmationToken IS NOT NULL')
            ->setParameter('id', $userId, UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Checks whether an email address is already used, or pending, on another account.
     */
    public function isEmailUnavailableFor(string $email, User $user): bool
    {
        $userId = $user->getId()
            ?? throw new \LogicException('The user must be persisted.');

        return null !== $this->createQueryBuilder('user')
            ->select('user.id')
            ->where('user.id != :userId')
            ->andWhere('(user.email = :email OR user.pendingEmail = :email)')
            ->setParameter('userId', $userId, UuidType::NAME)
            ->setParameter('email', mb_strtolower(trim($email)))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Clears an expired email change request only if it still matches the expected request.
     */
    public function clearEmailChangeRequestIfMatches(User $user, string $pendingEmail, string $tokenHash): bool
    {
        $userId = $user->getId()
            ?? throw new \LogicException('The user must be persisted.');

        $entityManager = $this->getEntityManager();

        $affectedRows = $entityManager
            ->createQueryBuilder()
            ->update(User::class, 'user')
            ->set('user.pendingEmail', 'NULL')
            ->set('user.emailChangeTokenHash', 'NULL')
            ->set('user.emailChangeRequestedAt', 'NULL')
            ->set('user.updatedAt', 'CURRENT_TIMESTAMP()')
            ->where('user.id = :userId')
            ->andWhere('user.pendingEmail = :pendingEmail')
            ->andWhere('user.emailChangeTokenHash = :tokenHash')
            ->setParameter('userId', $userId, UuidType::NAME)
            ->setParameter('pendingEmail', $pendingEmail)
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->execute();

        if (1 === $affectedRows) {
            $entityManager->refresh($user);
        } else {
            $entityManager->detach($user);
        }

        return 1 === $affectedRows;
    }

    /**
     * Confirms an email change only if the expected request is still current.
     */
    public function confirmEmailChangeIfMatches(User $user, string $pendingEmail, string $tokenHash, \DateTimeImmutable $requestedAt): bool
    {
        $userId = $user->getId()
            ?? throw new \LogicException('The user must be persisted.');

        $entityManager = $this->getEntityManager();

        $affectedRows = $entityManager
            ->createQueryBuilder()
            ->update(User::class, 'user')
            ->set('user.email', 'user.pendingEmail')
            ->set('user.pendingEmail', 'NULL')
            ->set('user.emailChangeTokenHash', 'NULL')
            ->set('user.emailChangeRequestedAt', 'NULL')
            ->set('user.updatedAt', 'CURRENT_TIMESTAMP()')
            ->where('user.id = :userId')
            ->andWhere('user.pendingEmail = :pendingEmail')
            ->andWhere('user.emailChangeTokenHash = :tokenHash')
            ->andWhere('user.emailChangeRequestedAt = :requestedAt')
            ->setParameter('userId', $userId, UuidType::NAME)
            ->setParameter('pendingEmail', $pendingEmail)
            ->setParameter('tokenHash', $tokenHash)
            ->setParameter('requestedAt', $requestedAt)
            ->getQuery()
            ->execute();

        if (1 === $affectedRows) {
            $entityManager->refresh($user);
        } else {
            $entityManager->detach($user);
        }

        return 1 === $affectedRows;
    }

    public function save(User $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }
}
