<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User\User;
use App\Repository\User\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final readonly class UserEmailChangeConfirmationController
{
    public function __construct(
        private UserRepository $userRepository,
        private VerifyEmailHelperInterface $verifyEmailHelper,
        #[Autowire('%app.email_verification_lifetime%')]
        private int $emailVerificationLifetime,
    ) {
    }

    #[Route('/api/users/confirm-email-change', name: 'app_confirm_user_email_change', methods: ['POST'])]
    public function __invoke(#[MapQueryParameter] Uuid $id, Request $request): Response
    {
        $user = $this->userRepository->find($id);

        if (!$user instanceof User) {
            return $this->invalidLinkResponse();
        }

        $pendingEmail = $user->getPendingEmail();
        $tokenHash = $user->getEmailChangeTokenHash();
        $requestedAt = $user->getEmailChangeRequestedAt();

        if (
            null === $pendingEmail
            || null === $tokenHash
            || null === $requestedAt
        ) {
            return $this->invalidLinkResponse();
        }

        $emailChangeToken = $request->query->get('emailChangeToken');

        if (
            !is_string($emailChangeToken)
            || '' === $emailChangeToken
            || !hash_equals($tokenHash, hash('sha256', $emailChangeToken))
        ) {
            return $this->invalidLinkResponse();
        }

        try {
            $this->verifyEmailHelper->validateEmailConfirmationFromRequest(
                $request,
                (string) $user->getId(),
                $pendingEmail,
            );
        } catch (ExpiredSignatureException) {
            $this->userRepository->clearEmailChangeRequestIfMatches(
                $user,
                $pendingEmail,
                $tokenHash,
            );

            return $this->invalidLinkResponse();
        } catch (VerifyEmailExceptionInterface) {
            return $this->invalidLinkResponse();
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

            return $this->invalidLinkResponse();
        }

        if ($this->userRepository->isEmailUnavailableFor($pendingEmail, $user)) {
            $this->userRepository->clearEmailChangeRequestIfMatches(
                $user,
                $pendingEmail,
                $tokenHash,
            );

            return $this->invalidLinkResponse();
        }

        try {
            $confirmed = $this->userRepository->confirmEmailChangeIfMatches(
                $user,
                $pendingEmail,
                $tokenHash,
                $requestedAt,
            );
        } catch (UniqueConstraintViolationException) {
            $this->userRepository->clearEmailChangeRequestIfMatches(
                $user,
                $pendingEmail,
                $tokenHash,
            );

            return $this->invalidLinkResponse();
        }

        if (!$confirmed) {
            return $this->invalidLinkResponse();
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function invalidLinkResponse(): Response
    {
        return new Response(status: Response::HTTP_BAD_REQUEST);
    }
}
