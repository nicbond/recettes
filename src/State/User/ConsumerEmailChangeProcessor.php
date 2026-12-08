<?php

declare(strict_types=1);

namespace App\State\User;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\DTO\User\ConsumerEmailChangeDTO;
use App\Entity\User\Consumer;
use App\Message\User\UserVerifyEmailChangeMessage;
use App\Repository\User\ConsumerRepository;
use App\Repository\User\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements ProcessorInterface<ConsumerEmailChangeDTO, null>
 */
final readonly class ConsumerEmailChangeProcessor implements ProcessorInterface
{
    public function __construct(
        private ConsumerRepository $consumerRepository,
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return null
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof ConsumerEmailChangeDTO) {
            throw new \LogicException(sprintf('Expected %s, got %s.', ConsumerEmailChangeDTO::class, get_debug_type($data)));
        }

        $previousUser = $context['previous_data'] ?? null;

        if (!$previousUser instanceof Consumer || null === $previousUser->getId()) {
            throw new \LogicException('The authenticated consumer could not be retrieved.');
        }

        // Reload the consumer to retrieve a managed Doctrine entity.
        $consumer = $this->consumerRepository->find($previousUser->getId());

        if (!$consumer instanceof Consumer) {
            throw new \LogicException('The authenticated consumer could not be found.');
        }

        $userId = (string) $consumer->getId();

        if (!$this->passwordHasher->isPasswordValid($consumer, $data->currentPassword)) {
            throw new BadRequestHttpException($this->translator->trans('form.password.invalid', [], 'validators'));
        }

        $newEmail = mb_strtolower(trim($data->newEmail));
        $currentEmail = $consumer->getEmail();

        if (null === $currentEmail || '' === trim($currentEmail)) {
            throw new \LogicException('The authenticated consumer has no email address.');
        }

        $currentEmail = mb_strtolower(trim($currentEmail));

        if ($newEmail === $currentEmail) {
            return null;
        }

        if ($this->userRepository->isEmailUnavailableFor($newEmail, $consumer)) {
            throw new ConflictHttpException($this->translator->trans('form.email.already_used', [], 'validators'));
        }

        $token = bin2hex(random_bytes(32));

        $consumer->setPendingEmail($newEmail);
        $consumer->setEmailChangeTokenHash(hash('sha256', $token));
        $consumer->setEmailChangeRequestedAt(new \DateTimeImmutable());

        try {
            $this->userRepository->save($consumer, true);
        } catch (UniqueConstraintViolationException $exception) {
            $this->logger->warning('Consumer email change: requested email is no longer available.', [
                'userId' => $userId,
                'emailHash' => hash('sha256', $newEmail),
            ]);

            throw new ConflictHttpException($this->translator->trans('form.email.already_used', [], 'validators'), $exception);
        }

        $this->messageBus->dispatch(new UserVerifyEmailChangeMessage(
            $userId,
            $newEmail,
            $token,
        ));

        $this->logger->info('Consumer email change: verification request dispatched.', [
            'userId' => $userId,
        ]);

        return null;
    }
}
