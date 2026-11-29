<?php

declare(strict_types=1);

namespace App\Security\Exception;

/**
 * Trop de demandes refusées depuis cette adresse : elle ne peut plus en déposer, jusqu'à ce qu'un administrateur supprime des refus.
 */
final class RegistrationBlockedException extends \DomainException
{
    public static function create(): self
    {
        return new self('Account requests from this address are blocked.');
    }
}
