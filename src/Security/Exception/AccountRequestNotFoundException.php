<?php

declare(strict_types=1);

namespace App\Security\Exception;

/**
 * Pas de demande en attente avec cet identifiant (inconnu, ou compte déjà actif) : indiscernables.
 */
final class AccountRequestNotFoundException extends \DomainException
{
    public static function create(): self
    {
        return new self('Account request not found.');
    }
}
