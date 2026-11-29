<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\Exception\InvalidEmailVerificationException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Confirmation de l'adresse e-mail d'une demande de compte : un lien à usage unique `ver_<identifiant>_<secret>` envoyé à
 * l'adresse saisie, valable 24 heures. Le serveur n'en garde que l'empreinte (comme pour les invitations) : il ne peut pas
 * reconstituer le lien. Confirmer ne donne aucun droit : l'administrateur décide toujours.
 */
final readonly class EmailVerification
{
    public const VALIDITY = 'PT24H';
    private const PATTERN = '/^ver_([0-9a-f]{32})_([A-Za-z0-9_-]{43})$/D';

    public function __construct(
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return non-empty-string le texte du lien à envoyer, seule trace du secret
     */
    public function issue(User $user): string
    {
        $secret = sodium_bin2base64(random_bytes(32), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $user->awaitEmailVerification(self::fingerprint($secret), $now->add(new \DateInterval(self::VALIDITY)));
        $this->users->save($user);

        return \sprintf('ver_%s_%s', str_replace('-', '', $user->getId()->toRfc4122()), $secret);
    }

    /**
     * @throws InvalidEmailVerificationException
     */
    public function confirm(#[\SensitiveParameter] string $token): User
    {
        if (1 !== preg_match(self::PATTERN, $token, $parts)) {
            throw InvalidEmailVerificationException::create();
        }
        $hex = $parts[1];
        $uuid = \sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
        $user = Uuid::isValid($uuid) ? $this->users->find(Uuid::fromString($uuid)) : null;
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if (null === $user || !$user->confirmEmail(self::fingerprint($parts[2]), $now)) {
            throw InvalidEmailVerificationException::create();
        }
        $this->users->save($user);

        return $user;
    }

    private static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', 'terrildb-email-verification'."\0".$secret);
    }
}
