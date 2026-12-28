<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Diagnostics\Replication\ExecutedGtids;

/**
 * Lit les transactions exécutées par UN serveur ; la comparaison entre une source et un réplica se fait ensuite, hors du driver
 * (`ErrantTransactionComparer`). Lecture de variables seulement : rien n'est envoyé qui change la réplication.
 */
interface ErrantTransactionDiagnostics
{
    public function status(): DiagnosticStatus;

    public function executed(): ExecutedGtids;
}
