<?php

declare(strict_types=1);

namespace App\Security\Exception;

/**
 * Le mot de passe est bon mais le compte attend la validation d'un administrateur. Elle n'est levée qu'APRÈS la vérification
 * du mot de passe : sans lui, on ne peut pas savoir si un compte existe ou s'il est en attente.
 */
final class AccountPendingException extends LoginFailedException
{
    public static function create(): self
    {
        return new self('The account is waiting for an administrator.');
    }
}
