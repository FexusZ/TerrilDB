<?php

declare(strict_types=1);

namespace App\Core\Diagnostics\Replication;

use App\Core\Diagnostics\DiagnosticStatus;

/**
 * Les transactions qu'un serveur dit avoir exécutées : `gtid_executed` (MySQL) ou `gtid_binlog_pos` (MariaDB), tels que le moteur les
 * rend. `set` est nul quand l'état n'est pas « disponible » (GTID éteints, droit refusé).
 */
final readonly class ExecutedGtids
{
    public function __construct(public DiagnosticStatus $status, public ?string $set)
    {
    }
}
