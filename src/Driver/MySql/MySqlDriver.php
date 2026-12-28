<?php

declare(strict_types=1);

namespace App\Driver\MySql;

use App\Core\Connection\ConnectionParameters;
use App\Core\Connection\Engine;
use App\Core\Diagnostics\ServerDiagnostics;
use App\Core\Diagnostics\Vitess\VitessTablet;
use App\Core\Driver\Driver;
use App\Core\Driver\ServerFlavour;
use App\Core\Driver\ServerVersion;
use App\Core\Driver\TargetConnection;
use App\Driver\DbalConnector;
use App\Driver\DbalDataExecutor;
use App\Driver\DbalDdlExecutor;
use Doctrine\DBAL\Connection;

/**
 * MySQL et MariaDB partagent le dialecte et information_schema : un seul driver les sert.
 */
final readonly class MySqlDriver implements Driver
{
    public function __construct(private DbalConnector $connector)
    {
    }

    public function engines(): array
    {
        return [Engine::MySql, Engine::MariaDb];
    }

    public function connect(Engine $engine, ConnectionParameters $parameters): TargetConnection
    {
        if (!\in_array($engine, $this->engines(), true)) {
            throw new \InvalidArgumentException(\sprintf('This driver does not serve "%s".', $engine->value));
        }

        $connection = $this->connector->connect($engine, $parameters);
        $version = self::version($connection);
        // Un vtgate envoie chaque lecture du catalogue à UN tablet : sessions, verrous, comptes, variables ou réplication d'un seul tablet
        // passeraient pour ceux du cluster (mesuré sur target-vitess). Aucun thème n'est servi, l'état dit pourquoi.
        $vitess = ServerFlavour::Vitess === $version?->flavour;

        return new TargetConnection($engine, new MySqlIntrospector($connection, $vitess), new MySqlQueryRunner($connection, $engine, $vitess), $connection->close(...), ddl: new DbalDdlExecutor($connection, $engine), data: new DbalDataExecutor($connection, $engine), diagnostics: $vitess && !VitessTablet::isTarget($parameters->database) ? new ServerDiagnostics($engine, tablets: new MySqlTabletDiagnostics($connection), migrations: new MySqlMigrationDiagnostics($connection), unsupportedReason: 'vitess_tablet_scope') : new ServerDiagnostics($engine, new MySqlSessionDiagnostics($connection, $engine), new MySqlLockDiagnostics($connection, $engine), new MySqlStatementDiagnostics($connection), variables: new MySqlVariableDiagnostics($connection, $engine), accounts: new MySqlAccountDiagnostics($connection, $engine), encryption: new MySqlEncryptionDiagnostics($connection), health: new MySqlHealthDiagnostics($connection), replication: new MySqlReplicationDiagnostics($connection, $engine), logs: new MySqlLogDiagnostics($connection, $engine), errant: new MySqlErrantTransactionDiagnostics($connection, $engine)), script: new MySqlScriptExecutor($connection, $engine), version: $version, streams: $vitess && !VitessTablet::isTarget($parameters->database) ? new MySqlStreamSources($this->connector, $engine, $parameters, $connection) : null);
    }

    /**
     * Lue une fois à l'ouverture ; une version illisible ne fait pas échouer la connexion.
     */
    private static function version(Connection $connection): ?ServerVersion
    {
        try {
            $text = $connection->fetchOne('SELECT VERSION()');
        } catch (\Throwable) {
            return null;
        }

        return \is_string($text) ? ServerVersion::parse($text) : null;
    }
}
