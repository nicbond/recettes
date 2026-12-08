<?php

declare(strict_types=1);

namespace App\MessageHandler\User;

use App\Entity\User\User;
use App\Event\UserEmailChangeRequestEvent;
use App\Message\User\UserVerifyEmailChangeMessage;
use App\Repository\User\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

#[AsMessageHandler]
final readonly class UserVerifyEmailChangeMessageHandler
{
    public function __construct(
        private LoggerInterface $logger,
        private UserRepository $userRepository,
        private EventDispatcherInterface $dispatcher,
        private VerifyEmailHelperInterface $verifyEmailHelper,
        #[Autowire('%app.front_url%')]
        private string $frontUrl,
        #[Autowire('%app.email_verification_lifetime%')]
        private int $emailVerificationLifetime,
    ) {
    }

    /**
     * @throws \Exception
     */
    public function __invoke(UserVerifyEmailChangeMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);

        if (!$user instanceof User) {
            $this->logger->warning(
                'UserVerifyEmailChangeMessage: User not found.',
                ['userId' => $message->userId]
            );

            return;
        }

        $pendingEmail = $user->getPendingEmail();
        $tokenHash = $user->getEmailChangeTokenHash();
        $requestedAt = $user->getEmailChangeRequestedAt();

        if (
            null === $pendingEmail
            || null === $tokenHash
            || null === $requestedAt
            || $pendingEmail !== $message->newEmail
            || !hash_equals($tokenHash, hash('sha256', $message->token))
        ) {
            $this->logger->info(
                'UserVerifyEmailChangeMessage: Request is no longer valid.',
                ['userId' => $message->userId]
            );

            return;
        }

        $expiresAt = $requestedAt->modify(
            sprintf('+%d seconds', $this->emailVerificationLifetime)
        );

        if ($expiresAt <= new \DateTimeImmutable()) {
            $this->userRepository->clearEmailChangeRequestIfMatches(
                $user,
                $pendingEmail,
                $tokenHash,
            );

            $this->logger->info(
                'UserVerifyEmailChangeMessage: Request has expired.',
                ['userId' => $message->userId]
            );

            return;
        }

        $signatureComponents = $this->verifyEmailHelper->generateSignature(
            'app_confirm_user_email_change',
            (string) $user->getId(),
            $pendingEmail,
            [
                'id' => (string) $user->getId(),
                'emailChangeToken' => $message->token,
            ]
        );

        $signedUrl = $signatureComponents->getSignedUrl();
        $queryString = parse_url($signedUrl, PHP_URL_QUERY);

        if (!is_string($queryString)) {
            throw new \LogicException('Unable to generate email change confirmation URL.');
        }

        $signedUrl = rtrim($this->frontUrl, '/')
            .'/verification-adresse-email?'
            .$queryString;

        $event = new UserEmailChangeRequestEvent(
            $user,
            $pendingEmail,
        );

        $event->setSignatureUrl($signedUrl);

        $this->dispatcher->dispatch($event);

        $this->logger->info(
            'UserVerifyEmailChangeMessage: Confirmation email dispatched successfully.',
            ['userId' => $message->userId]
        );
    }
}
