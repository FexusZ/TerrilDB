<?php

declare(strict_types=1);

namespace App\Core\Diagnostics\Replication;

use App\Core\Connection\Engine;
use App\Core\Diagnostics\DiagnosticStatus;

/**
 * Compare les transactions exécutées par une source et par un réplica. Pur : les deux textes sont lus par les drivers, la
 * différence se calcule ici (jamais par une requête qui porterait un texte reçu d'un autre serveur). MySQL : différence de jeux de
 * GTID. MariaDB : domaines où le réplica a un numéro plus grand (estimation). Les autres moteurs n'ont pas de GTID.
 */
final class ErrantTransactionComparer
{
    /** Longueur maximale d'un texte rendu. */
    private const MAX_TEXT = 500;

    public static function compare(Engine $engine, ExecutedGtids $source, ExecutedGtids $replica): ErrantTransactionReport
    {
        if (!\in_array($engine, [Engine::MySql, Engine::MariaDb], true)) {
            return ErrantTransactionReport::unreadable(DiagnosticStatus::unsupported('no_gtid'), null);
        }
        foreach (['source' => $source, 'replica' => $replica] as $side => $read) {
            if (!$read->status->isAvailable() || null === $read->set) {
                return ErrantTransactionReport::unreadable($read->status->isAvailable() ? DiagnosticStatus::failed() : $read->status, $side);
            }
        }

        try {
            if (Engine::MySql === $engine) {
                $theirs = MySqlGtidSet::parse((string) $source->set);
                $ours = MySqlGtidSet::parse((string) $replica->set);
                $errant = $ours->subtract($theirs);
                $behind = $theirs->subtract($ours);
            } else {
                $theirs = MariaDbGtidPosition::parse((string) $source->set);
                $ours = MariaDbGtidPosition::parse((string) $replica->set);
                $errant = $ours->aheadOf($theirs);
                $behind = $theirs->aheadOf($ours);
            }
        } catch (\InvalidArgumentException) {
            // On ne sait pas quel côté est illisible sans réessayer chacun : le premier qui ne s'analyse pas est nommé.
            return ErrantTransactionReport::unreadable(DiagnosticStatus::unsupported('gtid_unreadable'), self::unreadableSide($engine, $source, $replica));
        }

        [$errantText, $errantCut] = self::cut($errant->toString());
        [$behindText, $behindCut] = self::cut($behind->toString());

        return new ErrantTransactionReport(DiagnosticStatus::available(), null, $errantText, $errant->transactionCount(), $behindText, $behind->transactionCount(), $errantCut || $behindCut);
    }

    private static function unreadableSide(Engine $engine, ExecutedGtids $source, ExecutedGtids $replica): string
    {
        try {
            Engine::MySql === $engine ? MySqlGtidSet::parse((string) $source->set) : MariaDbGtidPosition::parse((string) $source->set);
        } catch (\InvalidArgumentException) {
            return 'source';
        }

        return 'replica';
    }

    /**
     * @return array{string, bool}
     */
    private static function cut(string $text): array
    {
        if (\strlen($text) <= self::MAX_TEXT) {
            return [$text, false];
        }

        return [substr($text, 0, self::MAX_TEXT), true];
    }
}
