<?php

declare(strict_types=1);

namespace App\Driver\MySql;

use App\Core\Connection\Engine;
use App\Core\Diagnostics\DiagnosticStatus;
use App\Core\Diagnostics\ErrantTransactionDiagnostics;
use App\Core\Diagnostics\Replication\ExecutedGtids;
use App\Driver\DbalCatalogReader;
use Doctrine\DBAL\Connection;

/**
 * Les transactions exécutées par le serveur : `gtid_executed` (MySQL, seulement si `gtid_mode` est ON ou ON_PERMISSIVE… sinon le jeu
 * est vide sans rien dire d'utile, donc l'état « GTID éteints ») ou `gtid_current_pos` (MariaDB : journal binaire ET position
 * d'esclave, ce que le serveur a vraiment appliqué). Lecture de variables globales : aucun droit particulier, rien n'est écrit.
 */
final readonly class MySqlErrantTransactionDiagnostics implements ErrantTransactionDiagnostics
{
    private DbalCatalogReader $catalog;

    public function __construct(Connection $connection, private Engine $engine)
    {
        $this->catalog = DbalCatalogReader::mysql($connection);
    }

    public function status(): DiagnosticStatus
    {
        return $this->executed()->status;
    }

    public function executed(): ExecutedGtids
    {
        return $this->catalog->read(function (Connection $c): ExecutedGtids {
            if (Engine::MariaDb === $this->engine) {
                return new ExecutedGtids(DiagnosticStatus::available(), self::text($c->fetchOne('SELECT @@GLOBAL.gtid_current_pos')));
            }
            $mode = strtoupper(self::text($c->fetchOne('SELECT @@GLOBAL.gtid_mode')));
            if ('OFF' === $mode) {
                return new ExecutedGtids(DiagnosticStatus::disabled('gtid_off'), null);
            }

            return new ExecutedGtids(DiagnosticStatus::available(), self::text($c->fetchOne('SELECT @@GLOBAL.gtid_executed')));
        });
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
