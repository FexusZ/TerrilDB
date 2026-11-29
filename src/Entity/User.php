<?php

declare(strict_types=1);

namespace App\Entity;

use App\Crypto\KdfParameters;
use App\Entity\Exception\InvalidUserException;
use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Compte utilisateur. On s'y connecte par e-mail ou par nom d'utilisateur, tous deux uniques et en
 * minuscules ; le nom d'utilisateur ne peut pas contenir « @ », ce qui rend la distinction sans ambiguïté.
 *
 * Aucun secret en clair : le mot de passe n'existe que sous forme de hash d'authentification, et le secret
 * TOTP que chiffré par la clé dérivée du mot de passe (il suit donc la rotation au changement de mot de passe).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\Index(name: 'idx_user_request_origin', columns: ['request_origin'])]
final class User
{
    public const MAX_NOTE = 500;
    /** Au-delà, les redemandes d'un compte refusé sont ignorées (plus d'alerte). */
    public const MAX_REATTEMPTS = 5;
    private const ARGON2ID_PREFIX = '$argon2id$';
    private const EMAIL_PATTERN = '/^[^@\s]+@[^@\s]+\.[^@\s]+$/D';
    private const EMAIL_MAX_LENGTH = 254;
    private const USERNAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{2,31}$/D';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: self::EMAIL_MAX_LENGTH, unique: true)]
    private string $email;

    /** @var non-empty-string */
    #[ORM\Column(length: 32, unique: true)]
    private string $username;

    #[ORM\Column(type: Types::TEXT)]
    private string $passwordHash;

    #[ORM\Column(length: 255)]
    private string $kdfParameters;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $totpSecret = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $totpLastStep = 0;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $recoveryCodeHashes = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    // Copie de la clé de chiffrement enveloppée par la phrase de récupération (jamais la phrase, jamais la clé en clair).
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $recoveryKey = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $recoveryCreatedAt = null;

    #[ORM\Column(length: 10, enumType: Role::class, options: ['default' => 'member'])]
    private Role $role;

    // Compte désactivé par un administrateur : plus de connexion, sessions et jetons refusés, rien n'est supprimé.
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(length: 10, enumType: AccountStatus::class, options: ['default' => 'active'])]
    private AccountStatus $status;

    // Décision d'un administrateur sur une demande refusée : note de contexte (jamais montrée au demandeur).
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $decisionNote = null;

    // Empreinte (HMAC) de l'adresse d'où la demande est venue, jamais l'adresse : sert à bloquer une adresse qui accumule les refus.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $requestOrigin = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    private int $reattempts = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $reattemptUnseen = false;

    // Confirmation de l'adresse e-mail d'une demande : empreinte du lien envoyé (jamais le lien) et sa limite. Absente = rien à confirmer.
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $emailVerificationHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $emailVerificationExpiresAt = null;

    // Verrou optimiste : deux écritures concurrentes sur le même compte ne s'écrasent pas en silence
    // (notamment pour qu'un code TOTP présenté deux fois en même temps ne passe qu'une fois).
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    public function __construct(
        string $email,
        string $username,
        string $passwordHash,
        KdfParameters $kdfParameters,
        \DateTimeImmutable $createdAt,
        Role $role = Role::Member,
        AccountStatus $status = AccountStatus::Active,
    ) {
        $this->role = $role;
        $this->status = $status;
        $this->id = Uuid::v7();
        $this->email = self::normalizeEmail($email);
        $this->username = self::normalizeUsername($username);
        $this->passwordHash = self::assertPasswordHash($passwordHash);
        $this->kdfParameters = $kdfParameters->toString();
        // Colonne sans fuseau : toujours en UTC, quel que soit le fuseau du serveur.
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    /**
     * @return non-empty-string
     */
    public function getUsername(): string
    {
        return $this->username;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function getKdfParameters(): KdfParameters
    {
        return KdfParameters::fromString($this->kdfParameters);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function hasRecovery(): bool
    {
        return null !== $this->recoveryKey;
    }

    public function getRecoveryKey(): ?string
    {
        return $this->recoveryKey;
    }

    public function getRecoveryCreatedAt(): ?\DateTimeImmutable
    {
        return $this->recoveryCreatedAt;
    }

    public function enableRecovery(string $wrappedKey, \DateTimeImmutable $at): void
    {
        if (1 !== preg_match('/^v\d+:[A-Za-z0-9+\/_=-]+$/D', $wrappedKey)) {
            throw new InvalidUserException('The recovery key must be stored encrypted.');
        }

        $this->recoveryKey = $wrappedKey;
        $this->recoveryCreatedAt = $at->setTimezone(new \DateTimeZone('UTC'));
    }

    public function disableRecovery(): void
    {
        $this->recoveryKey = null;
        $this->recoveryCreatedAt = null;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function isDisabled(): bool
    {
        return null !== $this->disabledAt;
    }

    public function getDisabledAt(): ?\DateTimeImmutable
    {
        return $this->disabledAt;
    }

    public function disable(\DateTimeImmutable $at): void
    {
        $this->disabledAt ??= $at->setTimezone(new \DateTimeZone('UTC'));
    }

    public function enable(): void
    {
        $this->disabledAt = null;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function isAdmin(): bool
    {
        return Role::Admin === $this->role;
    }

    public function getStatus(): AccountStatus
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return AccountStatus::Pending === $this->status;
    }

    public function isRejected(): bool
    {
        return AccountStatus::Rejected === $this->status;
    }

    public function approve(): void
    {
        $this->status = AccountStatus::Active;
        $this->reattemptUnseen = false;
    }

    public function reject(?string $note): void
    {
        $note = null === $note ? null : trim($note);
        if (null !== $note && mb_strlen($note) > self::MAX_NOTE) {
            throw new InvalidUserException('The note is too long.');
        }
        $this->status = AccountStatus::Rejected;
        $this->decisionNote = '' === $note ? null : $note;
        $this->reattemptUnseen = false;
    }

    public function awaitEmailVerification(string $fingerprint, \DateTimeImmutable $expiresAt): void
    {
        $this->emailVerificationHash = $fingerprint;
        $this->emailVerificationExpiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function isAwaitingEmailVerification(): bool
    {
        return null !== $this->emailVerificationHash;
    }

    /**
     * Vrai (une seule fois) si l'empreinte correspond et que le lien n'a pas expiré.
     */
    public function confirmEmail(string $fingerprint, \DateTimeImmutable $now): bool
    {
        if (null === $this->emailVerificationHash
            || null === $this->emailVerificationExpiresAt
            || !hash_equals($this->emailVerificationHash, $fingerprint)
            || $now > $this->emailVerificationExpiresAt) {
            return false;
        }
        $this->emailVerificationHash = null;
        $this->emailVerificationExpiresAt = null;

        return true;
    }

    public function getDecisionNote(): ?string
    {
        return $this->decisionNote;
    }

    public function recordRequestOrigin(string $origin): void
    {
        $this->requestOrigin = $origin;
    }

    public function getRequestOrigin(): ?string
    {
        return $this->requestOrigin;
    }

    /** Une personne refusée a redemandé : l'administrateur doit le voir tant qu'il ne l'a pas écarté. */
    public function recordReattempt(): void
    {
        ++$this->reattempts;
        $this->reattemptUnseen = true;
    }

    public function hasReachedReattemptLimit(): bool
    {
        return $this->reattempts >= self::MAX_REATTEMPTS;
    }

    public function dismissReattempts(): void
    {
        $this->reattemptUnseen = false;
    }

    public function getReattempts(): int
    {
        return $this->reattempts;
    }

    public function hasUnseenReattempt(): bool
    {
        return $this->reattemptUnseen;
    }

    /**
     * Changement de mot de passe : hash, paramètres de dérivation et secret TOTP rechiffré vont ensemble,
     * pour qu'aucun état intermédiaire (secret chiffré avec l'ancienne clé) ne soit jamais enregistré.
     */
    public function changePassword(string $passwordHash, KdfParameters $kdfParameters, ?string $rotatedTotpSecret): void
    {
        $passwordHash = self::assertPasswordHash($passwordHash);
        if ($this->isTotpEnabled() && (null === $rotatedTotpSecret || '' === $rotatedTotpSecret)) {
            throw new InvalidUserException('The TOTP secret must be re-encrypted along with the password.');
        }
        if (!$this->isTotpEnabled() && null !== $rotatedTotpSecret) {
            throw new InvalidUserException('There is no TOTP secret to re-encrypt.');
        }

        $this->passwordHash = $passwordHash;
        $this->kdfParameters = $kdfParameters->toString();
        // La copie de la clé enveloppée par la phrase est celle d'avant : elle n'ouvrirait plus rien.
        $this->disableRecovery();
        if (null !== $rotatedTotpSecret) {
            $this->totpSecret = $rotatedTotpSecret;
        }
    }

    /**
     * Remise à niveau du hash d'authentification quand le coût configuré a été relevé : seul le hash change,
     * la clé de chiffrement (donc les paramètres KDF et les secrets) reste identique.
     */
    public function rehashPassword(string $passwordHash): void
    {
        $this->passwordHash = self::assertPasswordHash($passwordHash);
    }

    public function isTotpEnabled(): bool
    {
        return null !== $this->totpSecret;
    }

    /**
     * Le secret TOTP chiffré (jamais en clair).
     */
    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function getTotpLastStep(): int
    {
        return $this->totpLastStep;
    }

    /**
     * @return list<string>
     */
    public function getRecoveryCodeHashes(): array
    {
        return $this->recoveryCodeHashes;
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function enableTotp(string $encryptedSecret, array $recoveryCodeHashes): void
    {
        if ('' === $encryptedSecret) {
            throw new InvalidUserException('The encrypted TOTP secret must not be empty.');
        }

        $this->totpSecret = $encryptedSecret;
        $this->totpLastStep = 0;
        $this->recoveryCodeHashes = $recoveryCodeHashes;
    }

    public function disableTotp(): void
    {
        $this->totpSecret = null;
        $this->totpLastStep = 0;
        $this->recoveryCodeHashes = [];
    }

    /**
     * Mémorise la période TOTP acceptée : un code ne peut pas être rejoué.
     */
    public function recordTotpStep(int $step): void
    {
        $this->assertTotpEnabled();
        if ($step <= $this->totpLastStep) {
            throw new InvalidUserException('A TOTP step can only move forward.');
        }

        $this->totpLastStep = $step;
    }

    /**
     * @param list<string> $recoveryCodeHashes
     */
    public function replaceRecoveryCodeHashes(array $recoveryCodeHashes): void
    {
        $this->assertTotpEnabled();

        $this->recoveryCodeHashes = $recoveryCodeHashes;
    }

    private function assertTotpEnabled(): void
    {
        if (!$this->isTotpEnabled()) {
            throw new InvalidUserException('TOTP is not enabled for this user.');
        }
    }

    private static function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (\strlen($email) > self::EMAIL_MAX_LENGTH || 1 !== preg_match(self::EMAIL_PATTERN, $email)) {
            throw new InvalidUserException('The email address is not valid.');
        }

        return $email;
    }

    /**
     * @return non-empty-string
     */
    private static function normalizeUsername(string $username): string
    {
        $username = strtolower($username);
        if (1 !== preg_match(self::USERNAME_PATTERN, $username)) {
            throw new InvalidUserException('The username must be 3 to 32 characters: lowercase letters, digits, dot, dash or underscore, starting with a letter or digit.');
        }

        /* @var non-empty-string $username le motif exige au moins 3 caractères */
        return $username;
    }

    private static function assertPasswordHash(string $passwordHash): string
    {
        if (!str_starts_with($passwordHash, self::ARGON2ID_PREFIX)) {
            throw new InvalidUserException('The password hash must be an Argon2id hash.');
        }

        return $passwordHash;
    }
}
