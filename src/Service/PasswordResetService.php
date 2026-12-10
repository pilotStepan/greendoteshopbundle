<?php

namespace Greendot\EshopBundle\Service;

use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Greendot\EshopBundle\Repository\Project\ClientRepository;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordToken;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\TooManyPasswordRequestsException;

/**
 * Service for handling password reset functionality.
 */
readonly class PasswordResetService
{
    public function __construct(
        private ClientRepository             $clientRepository,
        private ResetPasswordHelperInterface $resetPasswordHelper,
        private ManageMails                  $manageMails,
        private TranslatorInterface          $translator,
    ) {}

    /**
     * Handles a password-reset request for the given e-mail address.
     * @param string $emailFormData
     * @return ResetPasswordToken
     */
    public function requestPasswordReset(string $emailFormData): ResetPasswordToken
    {
        if (!$user = $this->clientRepository->findNonAnonymousByEmail($emailFormData)) {
            throw new RuntimeException($this->translator->trans('Registrovaný uživatel s tímto e-mailem nebyl nalezen'));
        }

        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
            $this->manageMails->sendTemplate(
                $this->manageMails->getBaseTemplate()
                    ->to($user->getMail())
                    ->subject($this->translator->trans('Žádost o obnovu hesla'))
                    ->htmlTemplate('email/auth/password_reset.html.twig')
                    ->context(['resetToken' => $resetToken]),
            );
        } catch (TooManyPasswordRequestsException $e) {
            $availableAt = $e->getAvailableAt();
            $now = new \DateTimeImmutable('now');
            $remainingSeconds = $availableAt->getTimestamp() - $now->getTimestamp();
            $remainingMinutes = max(1, ceil($remainingSeconds / 60));
            throw new RuntimeException($this->translator->trans(
                'Příliš mnoho pokusů o reset hesla. Zkuste to znovu za {minutes} minut',
                ['{minutes}' => (int) $remainingMinutes],
            ));
        } catch (ResetPasswordExceptionInterface $e) {
            throw new RuntimeException($this->translator->trans('Nepodařilo se resetovat heslo, zkuste to prosím znovu později'));
        }

        return $resetToken;
    }
}