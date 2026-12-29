<?php

declare(strict_types=1);

namespace App\Core\Diagnostics\Replication;

use App\Core\Diagnostics\DiagnosticStatus;

/**
 * Ce qui sépare les transactions d'une source et d'un réplica. `onlyOnReplica` = transactions que le réplica a exécutées et que la
 * source n'a pas (les « errantes » : elles feraient diverger une bascule) ; `onlyOnSource` = ce que le réplica n'a pas encore reçu ou
 * appliqué (un simple retard). Les textes sont bornés (`truncated`), les nombres sont ceux du jeu entier. `unavailableSide` dit quel
 * serveur n'a pas pu être lu (`source` ou `replica`).
 */
final readonly class ErrantTransactionReport
{
    public function __construct(
        public DiagnosticStatus $status,
        public ?string $unavailableSide,
        public ?string $onlyOnReplica,
        public int $onlyOnReplicaCount,
        public ?string $onlyOnSource,
        public int $onlyOnSourceCount,
        public bool $truncated,
    ) {
    }

    public static function unreadable(DiagnosticStatus $status, ?string $side): self
    {
        return new self($status, $side, null, 0, null, 0, false);
    }

    public function hasErrant(): bool
    {
        return $this->status->isAvailable() && $this->onlyOnReplicaCount > 0;
    }
}
