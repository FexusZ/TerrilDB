<?php

declare(strict_types=1);

namespace App\Tests\Integration\Driver;

use App\Core\Diagnostics\Replication\ErrantTransactionComparer;
use App\Core\Driver\Exception\TargetConnectionFailedException;
use App\Core\Driver\TargetConnection;
use App\Driver\DbalConnector;
use App\Driver\MySql\MySqlDriver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Les GTID exécutés lus sur de vrais serveurs, puis comparés. Une paire source / réplica jetable (profil `replication`) n'a aucune
 * transaction errante ; un MySQL jetable à part (greffon semi-synchrone, journal binaire et GTID, TARGET_SEMISYNC_MYSQL_URL) a
 * exécuté des transactions qu'une autre source ne connaît pas : comparé à elle, il est « errant », sans rien écrire nulle part.
 * Les cibles habituelles ont les GTID éteints : l'état le dit au lieu de répondre « aucune transaction ».
 */
#[Group('integration')]
final class ErrantTransactionDiagnosticsTest extends TestCase
{
    private function open(string $envVar, ?string $host = null): TargetConnection
    {
        $engine = TargetDatabase::engine($envVar);
        if (null !== $host) {
            // Le serveur source d'une paire a le mot de passe et le port de son réplica : seul l'hôte change.
            $url = (string) getenv($envVar);
            $swapped = preg_replace('/@[^:\/]+:/', '@'.$host.':', $url);
            putenv('TDB_ERRANT_SOURCE_URL='.$swapped);
            $envVar = 'TDB_ERRANT_SOURCE_URL';
        }
        $parameters = TargetDatabase::parameters($envVar);
        try {
            return (new MySqlDriver(new DbalConnector()))->connect($engine, $parameters);
        } catch (TargetConnectionFailedException) {
            self::markTestSkipped(\sprintf('%s is unreachable.', $envVar));
        }
    }

    public function testAMySqlPairHasNoErrantTransaction(): void
    {
        $source = $this->open('TARGET_REPLICA_MYSQL_URL', 'repl-mysql-source');
        $replica = $this->open('TARGET_REPLICA_MYSQL_URL');

        $report = ErrantTransactionComparer::compare($source->engine, $source->diagnostics()->errantTransactions()->executed(), $replica->diagnostics()->errantTransactions()->executed());
        $source->close();
        $replica->close();

        self::assertTrue($report->status->isAvailable());
        self::assertFalse($report->hasErrant());
        self::assertSame(0, $report->onlyOnReplicaCount);
    }

    public function testAMariaDbPairHasNoErrantTransaction(): void
    {
        $source = $this->open('TARGET_REPLICA_MARIADB_URL', 'repl-mariadb-source');
        $replica = $this->open('TARGET_REPLICA_MARIADB_URL');

        $report = ErrantTransactionComparer::compare($source->engine, $source->diagnostics()->errantTransactions()->executed(), $replica->diagnostics()->errantTransactions()->executed());
        $source->close();
        $replica->close();

        self::assertTrue($report->status->isAvailable());
        self::assertFalse($report->hasErrant());
    }

    public function testAServerThatRanItsOwnTransactionsIsErrantAgainstAnotherSource(): void
    {
        $source = $this->open('TARGET_REPLICA_MYSQL_URL', 'repl-mysql-source');
        $alone = $this->open('TARGET_SEMISYNC_MYSQL_URL');

        $read = $alone->diagnostics()->errantTransactions()->executed();
        $report = ErrantTransactionComparer::compare($source->engine, $source->diagnostics()->errantTransactions()->executed(), $read);
        $source->close();
        $alone->close();

        self::assertNotSame('', (string) $read->set, 'The standalone server has executed transactions of its own.');
        self::assertTrue($report->hasErrant());
        self::assertGreaterThan(0, $report->onlyOnReplicaCount);
        self::assertStringContainsString(':', (string) $report->onlyOnReplica);
    }

    public function testSharedTargetsWithoutGtidSayTheyAreOff(): void
    {
        $target = $this->open('TARGET_MYSQL_URL');

        $read = $target->diagnostics()->errantTransactions()->executed();
        $target->close();

        self::assertFalse($read->status->isAvailable());
        self::assertSame('gtid_off', $read->status->reason);
        self::assertNull($read->set);
    }
}
