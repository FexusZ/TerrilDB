<?php

declare(strict_types=1);

namespace App\Tests\Integration\Web;

use App\Audit\AuditAction;
use App\Tests\Integration\Driver\TargetDatabase;
use PHPUnit\Framework\Attributes\Group;

/**
 * La route « transactions errantes » de l'interface : deux connexions du demandeur, de même moteur. Les cibles habituelles ont les
 * GTID éteints (l'état le dit) ; une vraie paire jetable n'a aucune transaction errante.
 */
#[Group('integration')]
final class ErrantTransactionsWebTest extends WebApiTestCase
{
    private function saveTarget(string $envVar, string $name = 'Target'): string
    {
        $parameters = TargetDatabase::parameters($envVar);
        $created = $this->call('POST', '/web/connections', ['name' => $name, 'engine' => TargetDatabase::engine($envVar)->value, 'host' => $parameters->host, 'port' => $parameters->port, 'database' => $parameters->database, 'username' => $parameters->username, 'password' => $parameters->password()]);
        $id = self::arrayOf($created['connection'])['id'];
        self::assertIsString($id);

        return $id;
    }

    public function testRequiresASession(): void
    {
        $this->call('GET', '/web/diagnostics/errant-transactions?source=00000000-0000-7000-8000-000000000000&replica=00000000-0000-7000-8000-000000000001');

        self::assertSame(401, $this->statusCode());
    }

    public function testTwoDifferentValidConnectionsAreNeeded(): void
    {
        $this->seedAndLogin();
        $id = $this->saveTarget('TARGET_MYSQL_URL');

        $this->call('GET', '/web/diagnostics/errant-transactions?source='.$id.'&replica='.$id);
        self::assertSame(422, $this->statusCode());

        $this->call('GET', '/web/diagnostics/errant-transactions?source='.$id);
        self::assertSame(422, $this->statusCode());
    }

    public function testServersWithoutGtidSayTheyAreOffAndTheReadIsAudited(): void
    {
        $user = $this->seedAndLogin();
        $a = $this->saveTarget('TARGET_MYSQL_URL', 'A');
        $b = $this->saveTarget('TARGET_MYSQL_URL', 'B');

        $body = $this->call('GET', '/web/diagnostics/errant-transactions?source='.$a.'&replica='.$b);

        self::assertSame(200, $this->statusCode());
        self::assertSame('disabled', self::arrayOf($body['status'])['availability']);
        self::assertSame('gtid_off', self::arrayOf($body['status'])['reason']);
        self::assertSame('source', $body['unavailableSide']);
        self::assertFalse($body['hasErrant']);
        $events = array_values(array_filter($this->auditEvents($user, 'diagnostic'), static fn ($e): bool => AuditAction::DiagnosticRead === $e->getAction()));
        self::assertCount(1, $events);
        self::assertSame(['topic' => 'errant_transactions', 'engine' => 'mysql', 'replica' => $b, 'status' => 'disabled', 'errant' => 0, 'behind' => 0], $events[0]->getDetails());
    }

    public function testTwoEnginesCannotBeCompared(): void
    {
        $this->seedAndLogin();
        $a = $this->saveTarget('TARGET_MYSQL_URL', 'A');
        $b = $this->saveTarget('TARGET_POSTGRES_URL', 'B');

        $this->call('GET', '/web/diagnostics/errant-transactions?source='.$a.'&replica='.$b);

        self::assertSame(422, $this->statusCode());
    }

    public function testPostgreSqlHasNoGtid(): void
    {
        $this->seedAndLogin();
        $a = $this->saveTarget('TARGET_POSTGRES_URL', 'A');
        $b = $this->saveTarget('TARGET_POSTGRES_URL', 'B');

        $this->call('GET', '/web/diagnostics/errant-transactions?source='.$a.'&replica='.$b);

        self::assertSame(501, $this->statusCode());
    }

    public function testAnotherAccountsConnectionIsNotFound(): void
    {
        $this->seedUser('alice');
        $this->seedUser('bob');
        $this->login('alice');
        $a = $this->saveTarget('TARGET_MYSQL_URL', 'A');
        $b = $this->saveTarget('TARGET_MYSQL_URL', 'B');
        $this->call('POST', '/web/logout');
        $this->login('bob');

        $this->call('GET', '/web/diagnostics/errant-transactions?source='.$a.'&replica='.$b);

        self::assertSame(404, $this->statusCode());
    }
}
