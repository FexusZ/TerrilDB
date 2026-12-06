<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Realtime\AdminRequestsFeed;
use App\Repository\UserRepository;
use App\Security\Exception\RegistrationBlockedException;

/**
 * Dépôt d'une demande de compte sans invitation. Trois issues, toutes répondues pareil au demandeur (« en attente ») pour
 * qu'il ne sache pas si son identité est déjà connue : une demande nouvelle ; la redemande d'un compte déjà refusé (aucun
 * compte n'est créé, les administrateurs reçoivent une alerte d'un autre type, jusqu'à {@see User::MAX_REATTEMPTS} fois : la suite est ignorée) ; ou, avant tout, le blocage d'une adresse
 * dont {@see self::BLOCK_AFTER} demandes ont déjà été refusées. L'adresse n'est gardée que sous forme d'empreinte HMAC.
 */
final readonly class AccountRequestIntake
{
    public const BLOCK_AFTER = 5;

    public function __construct(
        private UserRegistrar $registrar,
        private UserRepository $users,
        private AccountRequestMailer $mailer,
        private EmailVerification $verification,
        private AdminRequestsFeed $feed,
        private string $secret,
    ) {
    }

    public function origin(?string $address): string
    {
        return hash_hmac('sha256', $address ?? 'unknown', $this->secret);
    }

    public function isBlocked(?string $address): bool
    {
        return $this->users->countRejectedFrom($this->origin($address)) >= self::BLOCK_AFTER;
    }

    /**
     * @throws RegistrationBlockedException
     */
    public function assertNotBlocked(?string $address): void
    {
        if ($this->isBlocked($address)) {
            throw RegistrationBlockedException::create();
        }
    }

    /**
     * `retry` : la redemande d'un compte refusé ; `ignored` : elle dépasse le plafond de {@see User::MAX_REATTEMPTS} et ne produit rien.
     *
     * @return array{user: User, retry: bool, ignored: bool}
     */
    public function submit(string $email, string $username, #[\SensitiveParameter] string $password, ?string $address): array
    {
        $refused = $this->users->findRejectedByIdentity($email, $username);
        if (null !== $refused && $refused->hasReachedReattemptLimit()) {
            return ['user' => $refused, 'retry' => true, 'ignored' => true];
        }
        if (null !== $refused) {
            $refused->recordReattempt();
            $this->users->save($refused);
            $this->feed->changed();
            $this->mailer->retryAfterRefusal($this->users->administratorEmails(), $refused->getUsername());

            return ['user' => $refused, 'retry' => true, 'ignored' => false];
        }

        $user = $this->registrar->requestAccess($email, $username, $password, $this->origin($address));
        if ($user->isPending()) {
            $this->feed->changed();
            if ($this->mailer->isEnabled()) {
                // Les administrateurs ne sont prévenus qu'une fois l'adresse confirmée (voir AccountRequestService::confirmEmail).
                $this->mailer->verification($user->getEmail(), $user->getUsername(), $this->verification->issue($user));
            } else {
                // Sans courrier, il n'y a rien à confirmer : la demande est tout de suite à traiter.
                $this->mailer->newRequest($this->users->administratorEmails(), $user->getUsername());
            }
        }

        return ['user' => $user, 'retry' => false, 'ignored' => false];
    }
}
