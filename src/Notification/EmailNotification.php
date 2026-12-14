<?php

declare(strict_types=1);

namespace App\Notification;

use App\DTO\ContactDTO;
use App\Entity\User\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;

readonly class EmailNotification implements ContactNotificationInterface, UserNotificationInterface
{
    public function __construct(private MailerInterface $mailer)
    {
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function send(ContactDTO $data): void
    {
        if (null === $data->service) {
            return;
        }

        $this->mailer->send(
            (new TemplatedEmail())
                ->to($data->service)
                ->from($data->email)
                ->subject('Demande de contact')
                ->htmlTemplate('emails/contact.html.twig')
                ->context(['data' => $data])
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws TransportExceptionInterface
     */
    public function sendToUser(
        User $user,
        string $subject,
        string $template,
        array $context = [],
    ): void {
        $emailAddress = $user->getEmail();

        if (null === $emailAddress || '' === $emailAddress) {
            throw new \LogicException(sprintf('Unable to send an email to user "%s" because the email address is missing.', $user->getId()?->toRfc4122() ?? 'unknown'));
        }

        $this->sendToUserAtEmailAddress(
            $user,
            $emailAddress,
            $subject,
            $template,
            $context,
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws TransportExceptionInterface
     */
    public function sendToUserAtEmailAddress(
        User $user,
        string $emailAddress,
        string $subject,
        string $template,
        array $context = [],
    ): void {
        $emailAddress = trim($emailAddress);

        if ('' === $emailAddress) {
            throw new \LogicException(sprintf('Unable to send an email to user "%s" because the email address is missing.', $user->getId()?->toRfc4122() ?? 'unknown'));
        }

        $this->mailer->send(
            (new TemplatedEmail())
                ->to($emailAddress)
                ->from('noreply@recettes.fr')
                ->subject($subject)
                ->htmlTemplate($template)
                ->context(array_merge($context, ['user' => $user]))
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws TransportExceptionInterface
     */
    public function sendToUserAtNewEmailAddress(
        User $user,
        string $newEmailAddress,
        string $subject,
        string $template,
        array $context = [],
    ): void {
        $emailAddress = trim($newEmailAddress);

        if ('' === $emailAddress) {
            throw new \LogicException(sprintf('Unable to send an email to user "%s" because the new email address is missing.', $user->getId()?->toRfc4122() ?? 'unknown'));
        }

        $this->sendToUserAtEmailAddress(
            $user,
            $emailAddress,
            $subject,
            $template,
            array_merge($context, ['newEmailAddress' => $emailAddress]),
        );
    }
}
