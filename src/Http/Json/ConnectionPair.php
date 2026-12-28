<?php

declare(strict_types=1);

namespace App\Http\Json;

use App\Core\Diagnostics\Exception\InvalidVariableQueryException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Les deux connexions d'une comparaison (`source` et `replica`) : deux identifiants valides et différents, sinon 422 `invalid_input`.
 */
final class ConnectionPair
{
    /**
     * @return array{Uuid, Uuid} source, réplica
     *
     * @throws InvalidVariableQueryException
     */
    public static function fromQuery(Request $request): array
    {
        return self::of($request->query->get('source'), $request->query->get('replica'));
    }

    /**
     * @return array{Uuid, Uuid}
     *
     * @throws InvalidVariableQueryException
     */
    public static function of(mixed $source, mixed $replica): array
    {
        if (!\is_string($source) || !\is_string($replica) || !Uuid::isValid($source) || !Uuid::isValid($replica)) {
            throw new InvalidVariableQueryException('Two connection identifiers are needed (source and replica).');
        }
        $a = Uuid::fromString($source);
        $b = Uuid::fromString($replica);
        if ($a->equals($b)) {
            throw new InvalidVariableQueryException('Two different connections are needed.');
        }

        return [$a, $b];
    }
}
