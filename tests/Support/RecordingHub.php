<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * Hub de test : garde les mises à jour publiées (statique, le conteneur est redémarré à chaque requête) ou échoue sur demande.
 */
final class RecordingHub implements HubInterface
{
    /** @var list<Update> */
    public static array $updates = [];
    public static bool $failing = false;

    public static function reset(): void
    {
        self::$updates = [];
        self::$failing = false;
    }

    public function getPublicUrl(): string
    {
        return '/.well-known/mercure';
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return null;
    }

    public function publish(Update $update): string
    {
        if (self::$failing) {
            throw new \RuntimeException('hub down');
        }
        self::$updates[] = $update;

        return 'urn:uuid:test';
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::V1;
    }

    public function getCookieName(): string
    {
        return 'mercureAuthorization';
    }
}
