<?php

declare(strict_types=1);

namespace App\Security\Exception;

/**
 * Lien de confirmation mal formé, inconnu, expiré ou déjà utilisé. Le message ne dit jamais lequel.
 */
final class InvalidEmailVerificationException extends \DomainException
{
    public static function create(): self
    {
        return new self('The verification link is not valid.');
    }
}
