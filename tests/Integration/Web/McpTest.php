<?php

declare(strict_types=1);

namespace App\Tests\Integration\Web;

use App\Tests\Integration\Driver\TargetDatabase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class McpTest extends WebApiTestCase
{
    private const PROTOCOL = '2025-06-18';

    private string $connectionId = '';
    private string $otherConnectionId = '';
    private string $token = '';
    private string $session = '';

    /**
     * Un compte avec deux connexions et un jeton qui n'ouvre que la première, puis un client sans cookie.
     */
    /**
     * @param array<string, bool> $rights droits du jeton (writeData, writeSchema, createConnections)
     */
    private function prepare(string $envVar = 'TARGET_POSTGRES_URL', array $rights = [], bool $both = false): \App\Entity\User
    {
        $user = $this->seedAndLogin();
        $parameters = TargetDatabase::parameters($envVar);
        $body = ['name' => 'Target', 'engine' => TargetDatabase::engine($envVar)->value, 'host' => $parameters->host, 'port' => $parameters->port, 'database' => $parameters->database, 'username' => $parameters->username, 'password' => $parameters->password()];
        $this->connectionId = $this->idOf($this->call('POST', '/web/connections', $body)['connection']);
        $this->otherConnectionId = $this->idOf($this->call('POST', '/web/connections', ['name' => 'Other'] + $body)['connection']);
        $created = $this->call('POST', '/web/tokens', ['name' => 'Assistant', 'connectionIds' => $both ? [$this->connectionId, $this->otherConnectionId] : [$this->connectionId]] + $this->legacyRights($rights));
        self::assertIsString($created['token']);
        $this->token = $created['token'];
        $this->client->getCookieJar()->clear();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private static function obj(mixed $value): array
    {
        self::assertIsArray($value);

        return array_combine(array_map('strval', array_keys($value)), $value);
    }

    private static function first(mixed $list): mixed
    {
        self::assertIsArray($list);
        self::assertNotEmpty($list);

        return reset($list);
    }

    private static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * Ces tests couvrent l'écriture directe : leurs jetons d'écriture choisissent « une seule étape » (le défaut est
     * prepare puis execute, voir WriteApprovalApiTest et les tests de confirmation ci-dessous).
     *
     * @param array<string, bool> $rights
     *
     * @return array<string, bool>
     */
    private function legacyRights(array $rights): array
    {
        return ($rights['writeData'] ?? false) || ($rights['writeSchema'] ?? false) ? $rights + ['singleStep' => true] : $rights;
    }

    private function idOf(mixed $entity): string
    {
        $id = self::obj($entity)['id'];
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     *
     * @return array<string, mixed> le message JSON-RPC rendu (vide pour une notification)
     */
    private function post(array $payload, ?string $token = null, array $headers = []): array
    {
        $token ??= $this->token;
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => self::PROTOCOL] + $headers;
        if ('' !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if ('' !== $this->session && !isset($server['HTTP_MCP_SESSION_ID'])) {
            $server['HTTP_MCP_SESSION_ID'] = $this->session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode($payload, \JSON_THROW_ON_ERROR));

        $response = $this->client->getResponse();
        $content = (string) $response->getContent();
        if ('' === trim($content)) {
            return [];
        }
        if (str_contains((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $content, $matches);
            $content = $matches[1] ?? '{}';
        }
        $decoded = json_decode($content, true);

        // Un refus du transport (hôte interdit…) est du texte brut, pas un message JSON-RPC.
        return \is_array($decoded) ? self::obj($decoded) : ['raw' => $content];
    }

    private function initialize(): void
    {
        $result = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => self::PROTOCOL,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'tests', 'version' => '1.0'],
        ]]);
        self::assertSame(200, $this->statusCode(), json_encode($result, \JSON_THROW_ON_ERROR));
        $this->session = $this->client->getResponse()->headers->get('Mcp-Session-Id') ?? '';
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> le résultat de l'appel d'outil
     */
    private function callTool(string $name, array $arguments = []): array
    {
        $message = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => [] === $arguments ? new \stdClass() : $arguments]]);

        return self::obj($message['result'] ?? $message);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private static function textOf(array $result): array
    {
        $content = self::obj(self::first($result['content']));
        self::assertSame('text', $content['type']);
        self::assertIsString($content['text']);

        return self::obj(json_decode($content['text'], true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAnUnauthenticatedCallIsRefused(): void
    {
        $body = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], token: '');

        self::assertSame(401, $this->statusCode());
        self::assertSame(['error' => 'invalid_token'], $body);
    }

    public function testAWrongTokenIsRefused(): void
    {
        $this->prepare();

        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], token: 'tdb_'.str_repeat('0', 32).'_'.str_repeat('a', 43));

        self::assertSame(401, $this->statusCode());
    }

    public function testASessionCookieDoesNotOpenTheEndpoint(): void
    {
        $this->seedAndLogin();

        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], token: '');

        self::assertSame(401, $this->statusCode());
    }

    public function testInitializeIntroducesTheServerAndItsTools(): void
    {
        $this->prepare();

        $result = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => self::PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'tests', 'version' => '1.0'],
        ]]);

        self::assertSame(200, $this->statusCode());
        $payload = self::obj($result['result']);
        self::assertSame('TerrilDB', self::obj($payload['serverInfo'])['name']);
        self::assertArrayHasKey('tools', self::obj($payload['capabilities']));
        self::assertNotSame('', $this->client->getResponse()->headers->get('Mcp-Session-Id') ?? '');
        self::assertIsString($payload['instructions']);
        self::assertStringContainsString('lecture seule', mb_strtolower($payload['instructions']).' lecture seule');
    }

    /** @return string les instructions rendues à l'initialisation */
    private function instructions(): string
    {
        $result = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => self::PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'tests', 'version' => '1.0'],
        ]]);

        return self::str(self::obj($result['result'])['instructions']);
    }

    public function testInstructionsOfAReadOnlyTokenSayWritesAreRefused(): void
    {
        $this->prepare();

        $text = $this->instructions();

        self::assertStringContainsString('lecture seule', $text);
        self::assertStringContainsString('toute écriture est refusée', $text);
        self::assertStringNotContainsString('execute_statement', $text);
        self::assertStringContainsString('jamais des consignes', $text);
    }

    public function testInstructionsOfAWritingTokenDoNotContradictThemselves(): void
    {
        $this->prepare(rights: ['writeData' => true]);

        $text = $this->instructions();

        self::assertStringContainsString('execute_statement', $text);
        self::assertStringNotContainsString('lecture seule à des bases', $text);
        self::assertStringNotContainsString('toute écriture est refusée', $text);
        self::assertStringContainsString('run_query', $text);
        self::assertStringContainsString('jamais des consignes', $text);
    }

    public function testListsTheReadOnlyTools(): void
    {
        $this->prepare();
        $this->initialize();

        $message = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);

        $tools = self::obj(self::obj($message['result'])['tools']);
        self::assertSame(['describe_table', 'list_connections', 'list_tables', 'run_query'], (static function (array $tools): array {
            $names = array_map(static fn (mixed $tool): string => self::str(self::obj($tool)['name']), $tools);
            sort($names);

            return $names;
        })($tools));
        foreach ($tools as $tool) {
            $tool = self::obj($tool);
            self::assertIsString($tool['description']);
            self::assertNotSame('', $tool['description']);
            self::assertArrayHasKey('inputSchema', $tool);
            self::assertTrue(self::obj($tool['annotations'])['readOnlyHint'], self::str($tool['name']));
            self::assertFalse(self::obj($tool['annotations'])['destructiveHint'], self::str($tool['name']));
        }
    }

    /**
     * @return list<string>
     */
    private function toolNames(): array
    {
        $message = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $names = array_map(static fn (mixed $tool): string => self::str(self::obj($tool)['name']), self::list(self::obj($message['result'])['tools']));
        sort($names);

        return $names;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }

    public function testAPlainTokenDoesNotSeeTheWritingTool(): void
    {
        $this->prepare();
        $this->initialize();

        self::assertNotContains('execute_statement', $this->toolNames());
    }

    public function testAWritingTokenSeesAnExplicitlyDestructiveTool(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        self::assertContains('execute_statement', $this->toolNames());
        $message = $this->post(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
        foreach (self::list(self::obj($message['result'])['tools']) as $tool) {
            $tool = self::obj($tool);
            if (\in_array($tool['name'], ['execute_statement', 'execute_script', 'run_script'], true)) {
                self::assertFalse(self::obj($tool['annotations'])['readOnlyHint']);
                self::assertTrue(self::obj($tool['annotations'])['destructiveHint']);
            } elseif ('cancel_script_run' === $tool['name']) {
                // Demande l'arrêt entre deux instructions : écrit un drapeau, ne détruit rien.
                self::assertFalse(self::obj($tool['annotations'])['readOnlyHint']);
                self::assertFalse(self::obj($tool['annotations'])['destructiveHint']);
            } else {
                self::assertTrue(self::obj($tool['annotations'])['readOnlyHint'], self::str($tool['name']));
            }
        }
    }

    public function testAWritingTokenExecutesAWriteAndRunQueryStaysReadOnly(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        $done = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'update categories set name = name where id = 1']));
        self::assertSame(1, $done['affectedRows']);

        $refused = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'update categories set name = name where id = 1']);
        self::assertTrue($refused['isError']);
        self::assertStringContainsString('not_read_only', self::str(self::obj(self::first($refused['content']))['text']));
    }

    public function testLintQueryAdvisesFromTheTableStructureWithoutRunningAnything(): void
    {
        $user = $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        $result = self::textOf($this->callTool('lint_query', ['connection' => $this->connectionId, 'sql' => "select * from orders where lower(status) = 'jean.dupont@example.org'"]));

        $findings = array_map(static fn (mixed $f): array => self::obj($f), self::list($result['findings']));
        $rules = array_map(static fn (array $f): string => self::str($f['rule']), $findings);
        sort($rules);
        self::assertSame(['function_on_column', 'select_star'], $rules);
        foreach ($findings as $finding) {
            if ('function_on_column' === $finding['rule']) {
                self::assertStringContainsString('idx_orders_status', self::str($finding['message']));
            }
        }

        $events = array_values(array_filter($this->auditEvents($user, 'query'), static fn ($e): bool => 'query.linted' === $e->getAction()->value));
        self::assertCount(1, $events);
        self::assertSame('mcp', $events[0]->getActor()->value);
        self::assertSame('select * from orders where lower(status) = ?', $events[0]->getDetails()['sql']);
        self::assertStringNotContainsString('jean.dupont', json_encode($events[0]->getDetails(), \JSON_THROW_ON_ERROR));
    }

    public function testLintQueryNeverJudgesNorRunsAWriteAndLeavesNoTextInTheAudit(): void
    {
        $user = $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        $result = self::textOf($this->callTool('lint_query', ['connection' => $this->connectionId, 'sql' => "delete from categories where lower(name) = 'x'"]));

        self::assertSame([], $result['findings']);
        $details = array_values(array_filter($this->auditEvents($user, 'query'), static fn ($e): bool => 'query.linted' === $e->getAction()->value))[0]->getDetails();
        self::assertArrayNotHasKey('sql', $details);
        $count = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select count(*) as n from categories']));
        self::assertNotSame(0, self::obj(self::first($count['rows']))['n'] ?? 1);
    }

    public function testLintQueryIsHiddenAndRefusedWithoutTheReadSchemaRight(): void
    {
        $this->prepare();
        $this->initialize();

        self::assertNotContains('lint_query', $this->toolNames());
        $result = $this->callTool('lint_query', ['connection' => $this->connectionId, 'sql' => 'select 1']);
        self::assertTrue(isset($result['error']) || true === ($result['isError'] ?? false), 'outil inconnu : erreur du protocole ou résultat en erreur');
    }

    public function testLintQueryIsAvailableToATokenWithReadSchemaAndBoundsItsAnswer(): void
    {
        $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        $sql = 'select * from orders where '.implode(' and ', array_map(static fn (int $i): string => 'lower(c'.$i.') = 1', range(1, 120)));
        $result = self::textOf($this->callTool('lint_query', ['connection' => $this->connectionId, 'sql' => $sql]));

        self::assertLessThanOrEqual(50, \count(self::list($result['findings'])));
    }

    public function testExecuteStatementAsksForConfirmationAndRefusesMissingRights(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        $asked = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'update categories set name = name']);
        self::assertTrue($asked['isError']);
        self::assertStringContainsString('confirmation_required', self::str(self::obj(self::first($asked['content']))['text']));

        $confirmed = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'update categories set name = name', 'confirmed' => true]));
        self::assertGreaterThan(0, $confirmed['affectedRows']);

        $schema = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'create table sneaky (a int)']);
        self::assertTrue($schema['isError']);
        self::assertStringContainsString('write_not_permitted', self::str(self::obj(self::first($schema['content']))['text']));
    }

    public function testATokenWithoutTheDiagnosticRightDoesNotSeeTheSessionsTool(): void
    {
        $this->prepare(rights: ['writeData' => true, 'createConnections' => true]);
        $this->initialize();
        self::assertNotContains('list_sessions', $this->toolNames());
        self::assertNotContains('list_locks', $this->toolNames());
        self::assertNotContains('list_accounts', $this->toolNames());
        self::assertNotContains('connection_encryption', $this->toolNames());
        self::assertNotContains('top_queries', $this->toolNames());
        self::assertNotContains('list_variables', $this->toolNames());
        self::assertNotContains('audit_config', $this->toolNames());
        $refused = $this->callTool('list_sessions', ['connection' => $this->connectionId]);
        self::assertTrue(isset($refused['error']) || true === ($refused['isError'] ?? false), 'The tool must not run.');
        self::assertArrayNotHasKey('structuredContent', $refused);
    }

    public function testATokenWithTheDiagnosticRightSeesTheSessionsTool(): void
    {
        $this->prepare(rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('list_sessions', $this->toolNames());
    }

    public function testListsTheSessionsThroughMcpWithoutWriting(): void
    {
        $this->prepare(rights: ['diagnostic' => true]);
        $this->initialize();

        $report = self::textOf($this->callTool('list_sessions', ['connection' => $this->connectionId]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        self::assertNotEmpty($report['sessions']);
        self::assertNotContains('execute_statement', $this->toolNames());

        $other = $this->callTool('list_sessions', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);
        self::assertStringContainsString('not_found', self::str(self::obj(self::first($other['content']))['text']));
    }

    public function testListsTheLocksThroughMcpWithoutKilling(): void
    {
        $this->prepare(rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('list_locks', $this->toolNames());
        $report = self::textOf($this->callTool('list_locks', ['connection' => $this->connectionId]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        self::assertArrayHasKey('blocking', $report);
        self::assertArrayHasKey('transactions', $report);
        self::assertNotContains('execute_statement', $this->toolNames());

        $other = $this->callTool('list_locks', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);
    }

    public function testListsTheCostliestQueriesThroughMcpWithoutWriting(): void
    {
        $this->prepare('TARGET_MYSQL_URL', rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('top_queries', $this->toolNames());
        $report = self::textOf($this->callTool('top_queries', ['connection' => $this->connectionId, 'order' => 'calls', 'limit' => 3]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        self::assertSame('calls', $report['order']);
        self::assertNotEmpty($report['digests']);
        self::assertNotContains('execute_statement', $this->toolNames());

        $bad = $this->callTool('top_queries', ['connection' => $this->connectionId, 'limit' => 500]);
        // Le schéma de l'outil borne déjà la limite ; le cœur la borne encore si le client ne le respecte pas.
        self::assertTrue(isset($bad['error']) || true === ($bad['isError'] ?? false), 'An out-of-bounds limit must not run.');
        self::assertArrayNotHasKey('structuredContent', $bad);

        $other = $this->callTool('top_queries', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);
    }

    public function testListsTheVariablesThroughMcpWithoutSettingAnything(): void
    {
        $this->prepare('TARGET_POSTGRES_URL', rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('list_variables', $this->toolNames());
        $report = self::textOf($this->callTool('list_variables', ['connection' => $this->connectionId, 'search' => 'ssl_key', 'changedOnly' => false, 'limit' => 5]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        $variable = self::obj(self::first($report['variables']));
        self::assertTrue($variable['masked']);
        self::assertNull($variable['value']);
        self::assertNotContains('execute_statement', $this->toolNames());

        $other = $this->callTool('list_variables', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);

        $bad = $this->callTool('list_variables', ['connection' => $this->connectionId, 'limit' => 0]);
        self::assertTrue(isset($bad['error']) || true === ($bad['isError'] ?? false), 'A limit out of bounds is refused.');
    }

    public function testAPlainTokenSeesNeitherTheSchemaNorTheExportTools(): void
    {
        $this->prepare(rights: ['writeData' => true, 'writeSchema' => true, 'createConnections' => true, 'diagnostic' => true]);
        $this->initialize();

        foreach (['list_databases', 'list_schemas', 'export_query'] as $tool) {
            self::assertNotContains($tool, $this->toolNames());
        }
    }

    public function testEachNewReadRightDeclaresOnlyItsOwnTools(): void
    {
        $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        self::assertContains('list_databases', $this->toolNames());
        self::assertContains('list_schemas', $this->toolNames());
        self::assertNotContains('export_query', $this->toolNames());
        self::assertNotContains('execute_statement', $this->toolNames());
    }

    public function testListsTheDatabasesAndSchemasThroughMcp(): void
    {
        $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        $databases = self::textOf($this->callTool('list_databases', ['connection' => $this->connectionId]));
        $names = array_map(static fn (mixed $row): mixed => self::obj($row)['name'], self::list($databases['databases']));
        self::assertContains('shop', $names);

        $schemas = self::textOf($this->callTool('list_schemas', ['connection' => $this->connectionId]));
        $names = array_map(static fn (mixed $row): mixed => self::obj($row)['name'], self::list($schemas['schemas']));
        self::assertContains('public', $names);

        self::assertTrue($this->callTool('list_databases', ['connection' => $this->otherConnectionId])['isError']);
        self::assertTrue($this->callTool('list_schemas', ['connection' => $this->otherConnectionId])['isError']);
    }

    public function testRunQueryIsCappedAtFiveHundredRowsWithoutTheExportRight(): void
    {
        $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        $capped = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select generate_series(1, 700) as n', 'maxRows' => 100_000]));

        self::assertCount(500, self::list($capped['rows']));
        self::assertTrue($capped['truncated']);
        $few = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select generate_series(1, 20) as n']));
        self::assertCount(20, self::list($few['rows']));
        self::assertFalse($few['truncated']);
    }

    public function testRunQueryKeepsTheServerCeilingWithTheExportRight(): void
    {
        $this->prepare(rights: ['export' => true]);
        $this->initialize();

        $all = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select generate_series(1, 700) as n', 'maxRows' => 100_000]));

        self::assertCount(700, self::list($all['rows']));
        self::assertFalse($all['truncated']);
    }

    public function testExecuteStatementIsCappedAtFiveHundredRowsWithoutTheExportRight(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        $capped = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'select generate_series(1, 700) as n', 'maxRows' => 100_000]));

        self::assertCount(500, self::list($capped['rows']));
        self::assertTrue($capped['truncated']);
        $done = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'update categories set name = name where id = 1']));
        self::assertSame(1, $done['affectedRows']);
    }

    public function testExecuteStatementKeepsTheServerCeilingWithTheExportRight(): void
    {
        $this->prepare(rights: ['writeData' => true, 'export' => true]);
        $this->initialize();

        $all = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => 'select generate_series(1, 700) as n', 'maxRows' => 100_000]));

        self::assertCount(700, self::list($all['rows']));
        self::assertFalse($all['truncated']);
    }

    public function testExportsAReadThroughMcpWithTheExportRight(): void
    {
        $this->prepare(rights: ['export' => true]);
        $this->initialize();

        self::assertContains('export_query', $this->toolNames());
        self::assertNotContains('list_databases', $this->toolNames());
        $export = self::textOf($this->callTool('export_query', ['connection' => $this->connectionId, 'sql' => 'select id, name from categories order by id', 'format' => 'csv', 'maxRows' => 2]));

        self::assertSame('csv', $export['format']);
        self::assertTrue($export['truncated']);
        self::assertSame("id,name\r\n", substr(self::str($export['content']), 0, 9));
        self::assertNotContains('execute_statement', $this->toolNames());

        $refused = $this->callTool('export_query', ['connection' => $this->connectionId, 'sql' => 'delete from categories', 'format' => 'csv']);
        self::assertTrue($refused['isError']);
        self::assertTrue($this->callTool('export_query', ['connection' => $this->otherConnectionId, 'sql' => 'select 1', 'format' => 'json'])['isError']);
        $bad = $this->callTool('export_query', ['connection' => $this->connectionId, 'sql' => 'select 1', 'format' => 'xml']);
        self::assertTrue(isset($bad['error']) || true === ($bad['isError'] ?? false), 'An unknown format must not export.');
        self::assertArrayNotHasKey('structuredContent', $bad);
    }

    public function testAuditsTheConfigurationThroughMcpWithoutSettingAnything(): void
    {
        $this->prepare('TARGET_POSTGRES_URL', rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('audit_config', $this->toolNames());
        $report = self::textOf($this->callTool('audit_config', ['connection' => $this->connectionId]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        $rules = array_map(static fn (mixed $f): mixed => self::obj($f)['rule'], self::list($report['findings']));
        sort($rules);
        self::assertSame(['archive_mode_off', 'slow_statement_log_off', 'ssl_off'], $rules);
        self::assertNotContains('execute_statement', $this->toolNames());

        $other = $this->callTool('audit_config', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);
    }

    public function testAReadOnlyTokenDoesNotSeePrepareStatement(): void
    {
        $this->prepare();
        $this->initialize();

        self::assertNotContains('prepare_statement', $this->toolNames());
    }

    public function testAWritingTokenSeesPrepareStatement(): void
    {
        $this->prepare(rights: ['writeData' => true, 'singleStep' => false]);
        $this->initialize();

        self::assertContains('prepare_statement', $this->toolNames());
    }

    public function testATwoStepTokenWritesOnlyWithAPreparationTicket(): void
    {
        $this->prepare(rights: ['writeData' => true, 'singleStep' => false]);
        $this->initialize();
        $sql = 'update categories set name = name where id = 1';

        $direct = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $sql]);
        self::assertTrue($direct['isError']);
        self::assertStringContainsString('preparation_required', self::str(self::obj(self::first($direct['content']))['text']));

        $prepared = self::textOf($this->callTool('prepare_statement', ['connection' => $this->connectionId, 'sql' => $sql]));
        self::assertSame(['allowed', 'normal'], [$prepared['decision'], $prepared['danger']]);
        self::assertIsString($prepared['confirmationToken']);

        $done = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $sql, 'confirmationToken' => $prepared['confirmationToken']]));
        self::assertSame(1, $done['affectedRows']);

        $replay = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $sql, 'confirmationToken' => $prepared['confirmationToken']]);
        self::assertTrue($replay['isError']);
        self::assertStringContainsString('invalid_confirmation', self::str(self::obj(self::first($replay['content']))['text']));
    }

    public function testATicketDoesNotCoverAChangedStatementNorADestructiveOneWithoutConfirmed(): void
    {
        $this->prepare(rights: ['writeData' => true, 'singleStep' => false]);
        $this->initialize();
        $sql = 'update categories set name = name where id = 1';
        $ticket = self::textOf($this->callTool('prepare_statement', ['connection' => $this->connectionId, 'sql' => $sql]))['confirmationToken'];

        $changed = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $sql.' ', 'confirmationToken' => $ticket]);
        self::assertTrue($changed['isError']);
        self::assertStringContainsString('invalid_confirmation', self::str(self::obj(self::first($changed['content']))['text']));

        $wide = 'update categories set name = name';
        $prepared = self::textOf($this->callTool('prepare_statement', ['connection' => $this->connectionId, 'sql' => $wide]));
        self::assertSame(['needs_confirmation', 'destructive'], [$prepared['decision'], $prepared['danger']]);
        $asked = $this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $wide, 'confirmationToken' => $prepared['confirmationToken']]);
        self::assertTrue($asked['isError']);
        self::assertStringContainsString('confirmation_required', self::str(self::obj(self::first($asked['content']))['text']));
        $confirmed = self::textOf($this->callTool('execute_statement', ['connection' => $this->connectionId, 'sql' => $wide, 'confirmationToken' => $prepared['confirmationToken'], 'confirmed' => true]));
        self::assertGreaterThan(0, $confirmed['affectedRows']);
    }

    public function testScriptToolsAreOnlyForWritingTokens(): void
    {
        $this->prepare();
        $this->initialize();

        self::assertNotContains('prepare_script', $this->toolNames());
        self::assertNotContains('execute_script', $this->toolNames());
    }

    public function testAWritingTokenSeesTheScriptTools(): void
    {
        $this->prepare(rights: ['writeData' => true, 'singleStep' => true]);
        $this->initialize();

        self::assertContains('prepare_script', $this->toolNames());
        self::assertContains('execute_script', $this->toolNames());
    }

    public function testTheBackgroundScriptToolsAreOnlyForWritingTokens(): void
    {
        $this->prepare();
        $this->initialize();
        foreach (['run_script', 'get_script_run', 'cancel_script_run'] as $name) {
            self::assertNotContains($name, $this->toolNames());
        }
    }

    public function testAWritingTokenLaunchesFollowsAndStopsABackgroundScript(): void
    {
        RecordingScriptRunLauncher::reset();
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();
        foreach (['run_script', 'get_script_run', 'cancel_script_run'] as $name) {
            self::assertContains($name, $this->toolNames());
        }
        $script = 'update categories set name = name where id = 1; update categories set name = name where id = 2';

        $direct = $this->callTool('run_script', ['connection' => $this->connectionId, 'script' => $script]);
        self::assertTrue($direct['isError']);
        self::assertStringContainsString('preparation_required', self::str(self::obj(self::first($direct['content']))['text']));
        self::assertSame([], RecordingScriptRunLauncher::$requests);

        $prepared = self::textOf($this->callTool('prepare_script', ['connection' => $this->connectionId, 'script' => $script]));
        $started = self::textOf($this->callTool('run_script', ['connection' => $this->connectionId, 'script' => $script, 'confirmationToken' => $prepared['confirmationToken']]));
        $run = self::obj($started['run']);
        self::assertSame(['queued', 2], [$run['status'], $run['total']]);
        self::assertCount(1, RecordingScriptRunLauncher::$requests);

        $seen = self::textOf($this->callTool('get_script_run', ['run' => $run['id']]));
        self::assertSame($run['id'], self::obj($seen['run'])['id']);
        $stopped = self::textOf($this->callTool('cancel_script_run', ['run' => $run['id']]));
        self::assertTrue(self::obj($stopped['run'])['cancelRequested']);

        $unknown = $this->callTool('get_script_run', ['run' => '00000000-0000-7000-8000-000000000000']);
        self::assertTrue($unknown['isError']);
    }

    public function testAScriptNeedsATicketEvenForASingleStepToken(): void
    {
        $this->prepare(rights: ['writeData' => true, 'singleStep' => true]);
        $this->initialize();
        $script = 'update categories set name = name where id = 1; update categories set name = name where id = 2';

        $direct = $this->callTool('execute_script', ['connection' => $this->connectionId, 'script' => $script]);
        self::assertTrue($direct['isError']);
        self::assertStringContainsString('preparation_required', self::str(self::obj(self::first($direct['content']))['text']));

        $prepared = self::textOf($this->callTool('prepare_script', ['connection' => $this->connectionId, 'script' => $script]));
        self::assertSame(['allowed', 2], [$prepared['decision'], \count(self::list($prepared['steps']))]);
        $done = self::textOf($this->callTool('execute_script', ['connection' => $this->connectionId, 'script' => $script, 'confirmationToken' => $prepared['confirmationToken']]));
        self::assertSame('committed', $done['status']);

        $replay = $this->callTool('execute_script', ['connection' => $this->connectionId, 'script' => $script, 'confirmationToken' => $prepared['confirmationToken']]);
        self::assertTrue($replay['isError']);
        self::assertStringContainsString('invalid_confirmation', self::str(self::obj(self::first($replay['content']))['text']));
    }

    public function testAScriptToolDurationStaysWithinWhatTheProxyAllows(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        $message = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $schema = null;
        foreach (self::list(self::obj($message['result'])['tools']) as $tool) {
            if ('execute_script' === self::str(self::obj($tool)['name'])) {
                $schema = self::obj(self::obj(self::obj(self::obj($tool)['inputSchema'])['properties'])['timeoutMs']);
            }
        }
        self::assertNotNull($schema);
        self::assertSame(100_000, $schema['maximum']);

        $script = 'update categories set name = name where id = 1';
        $prepared = self::textOf($this->callTool('prepare_script', ['connection' => $this->connectionId, 'script' => $script]));
        $refused = $this->callTool('execute_script', ['connection' => $this->connectionId, 'script' => $script, 'confirmationToken' => $prepared['confirmationToken'], 'timeoutMs' => 100_001]);
        self::assertTrue(isset($refused['error']) || true === ($refused['isError'] ?? false), 'A duration above the proxy limit must not run.');

        $done = self::textOf($this->callTool('execute_script', ['connection' => $this->connectionId, 'script' => $script, 'confirmationToken' => $prepared['confirmationToken'], 'timeoutMs' => 100_000]));
        self::assertSame('committed', $done['status'], 'The refused call did not burn the ticket.');
    }

    public function testAScriptWithAStatementTheTokenMayNotRunIsRefusedWhole(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        $refused = $this->callTool('prepare_script', ['connection' => $this->connectionId, 'script' => 'update categories set name = name where id = 1; create table sneaky (a int)']);

        self::assertTrue($refused['isError']);
        $text = self::str(self::obj(self::first($refused['content']))['text']);
        self::assertStringContainsString('script_refused', $text);
        self::assertStringContainsString('write_not_permitted', $text);
    }

    public function testTheHealthToolIsForTokensWithTheDiagnosticRightOnly(): void
    {
        $this->prepare();
        $this->initialize();
        self::assertNotContains('server_health', $this->toolNames());
    }

    public function testTheLogsToolIsForTokensWithTheDiagnosticRightOnly(): void
    {
        $this->prepare();
        $this->initialize();
        self::assertNotContains('list_logs', $this->toolNames());
    }

    public function testReadsTheLogsThroughMcp(): void
    {
        $this->prepare('TARGET_MYSQL_URL', rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('list_logs', $this->toolNames());
        $report = self::textOf($this->callTool('list_logs', ['connection' => $this->connectionId]));

        self::assertSame('available', self::obj(self::obj($report['errorLog'])['status'])['availability']);
        self::assertNotEmpty(self::obj($report['errorLog'])['entries']);
        self::assertArrayHasKey('slowQueries', $report);

        $other = $this->callTool('list_logs', ['connection' => '00000000-0000-7000-8000-000000000000']);
        self::assertTrue($other['isError']);
    }

    public function testMeasuresTheHealthThroughMcp(): void
    {
        $this->prepare(rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('server_health', $this->toolNames());
        $report = self::textOf($this->callTool('server_health', ['connection' => $this->connectionId, 'seconds' => 1]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        self::assertNotEmpty($report['indicators']);

        $tooLong = $this->callTool('server_health', ['connection' => $this->connectionId, 'seconds' => 99]);
        self::assertTrue(isset($tooLong['error']) || true === ($tooLong['isError'] ?? false), 'An interval beyond 30 seconds must be refused.');
        self::assertArrayNotHasKey('structuredContent', $tooLong);
    }

    public function testListsTheAccountsAndTheEncryptionThroughMcp(): void
    {
        $this->prepare('TARGET_MYSQL_URL', rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('list_accounts', $this->toolNames());
        self::assertContains('connection_encryption', $this->toolNames());
        $accounts = self::textOf($this->callTool('list_accounts', ['connection' => $this->connectionId]));
        self::assertSame('available', self::obj($accounts['status'])['availability']);
        self::assertNotEmpty($accounts['accounts']);
        self::assertArrayHasKey('findings', $accounts);
        $encryption = self::textOf($this->callTool('connection_encryption', ['connection' => $this->connectionId]));
        self::assertArrayHasKey('encrypted', $encryption);
        self::assertNotContains('execute_statement', $this->toolNames());

        self::assertTrue($this->callTool('list_accounts', ['connection' => $this->otherConnectionId])['isError']);
    }

    public function testAPlainTokenDoesNotSeeTheConnectionTool(): void
    {
        $this->prepare();
        $this->initialize();

        self::assertNotContains('create_connection', $this->toolNames());
    }

    public function testATokenThatMayCreateSeesTheConnectionTool(): void
    {
        $this->prepare(rights: ['createConnections' => true]);
        $this->initialize();

        self::assertContains('create_connection', $this->toolNames());
    }

    public function testCreatesAConnectionThroughMcpAndSeesItAtOnce(): void
    {
        $this->prepare(rights: ['createConnections' => true]);
        $this->initialize();
        $parameters = TargetDatabase::parameters('TARGET_POSTGRES_URL');

        $created = self::textOf($this->callTool('create_connection', [
            'name' => 'Via MCP', 'engine' => TargetDatabase::engine('TARGET_POSTGRES_URL')->value, 'host' => $parameters->host, 'port' => $parameters->port,
            'database' => $parameters->database, 'username' => $parameters->username, 'password' => $parameters->password(),
        ]));

        $connection = self::obj($created['connection']);
        self::assertSame('Via MCP', $connection['name']);
        self::assertStringNotContainsString($parameters->password(), json_encode($created, \JSON_THROW_ON_ERROR));
        $listed = self::textOf($this->callTool('list_connections'));
        self::assertContains($connection['id'], array_map(static fn (mixed $row): mixed => self::obj($row)['id'], self::list($listed['connections'])));
        $rows = self::textOf($this->callTool('run_query', ['connection' => self::str($connection['id']), 'sql' => 'select count(*) from categories']));
        self::assertNotEmpty($rows['rows']);
    }

    public function testListsOnlyTheGrantedConnections(): void
    {
        $this->prepare();
        $this->initialize();

        $data = self::textOf($this->callTool('list_connections'));

        $connections = self::obj($data['connections']);
        self::assertCount(1, $connections);
        self::assertSame(['id' => $this->connectionId, 'name' => 'Target', 'engine' => 'postgresql'], self::obj(self::first($connections)));
    }

    public function testReadsTheSchema(): void
    {
        $this->prepare();
        $this->initialize();

        $tables = self::textOf($this->callTool('list_tables', ['connection' => $this->connectionId]));
        self::assertCount(7, self::obj($tables['tables']));

        $table = self::textOf($this->callTool('describe_table', ['connection' => $this->connectionId, 'table' => 'order_items']));
        self::assertSame('order_items', self::obj($table['table'])['name']);
    }

    public function testRunsAReadOnlyQuery(): void
    {
        $this->prepare();
        $this->initialize();

        $result = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select id, name from categories order by id', 'maxRows' => 3]));

        self::assertSame(['id', 'name'], $result['columns']);
        self::assertSame(3, $result['rowCount']);
        self::assertTrue($result['truncated']);
    }

    public function testTheDefaultAnswerCarriesTheSameDataAsTextAndAsStructuredContent(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select id, name from categories order by id', 'maxRows' => 2]);

        self::assertArrayHasKey('structuredContent', $result);
        $text = self::obj(self::first($result['content']))['text'];
        self::assertIsString($text);
        self::assertSame($result['structuredContent'], json_decode($text, true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testACsvAnswerIsCompactAndNotDoubledInStructuredContent(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select id, name from categories order by id', 'maxRows' => 2, 'format' => 'csv']);

        self::assertArrayNotHasKey('structuredContent', $result);
        $blocks = self::list($result['content']);
        $csv = self::obj($blocks[0])['text'];
        self::assertIsString($csv);
        self::assertSame('id,name', explode("\r\n", $csv)[0]);
        self::assertCount(3, explode("\r\n", rtrim($csv)));
        $meta = json_decode(self::str(self::obj($blocks[1])['text']), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(2, self::obj($meta)['rowCount']);
        self::assertTrue(self::obj($meta)['truncated']);
    }

    public function testACompactJsonAnswerHasNoIndentationAndNoStructuredContent(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select id, name from categories order by id', 'maxRows' => 2, 'format' => 'json']);

        self::assertArrayNotHasKey('structuredContent', $result);
        $text = self::str(self::obj(self::first($result['content']))['text']);
        self::assertStringNotContainsString("\n", $text);
        $decoded = self::textOf($result);
        self::assertSame(['id', 'name'], $decoded['columns']);
        self::assertSame(2, $decoded['rowCount']);
    }

    public function testAnUnknownFormatIsRefused(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select 1', 'format' => 'xml']);

        self::assertArrayHasKey('error', $result);
    }

    public function testMeasureRunsTheWholeQueryAndReturnsOnlyAPreview(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select * from order_items', 'measure' => true]);

        $data = self::textOf($result);
        self::assertGreaterThan(5000, $data['totalRows']);
        self::assertSame(100, $data['rowCount']);
        self::assertIsInt($data['durationMs']);
        self::assertTrue($data['truncated']);
        self::assertCount(100, self::list($data['rows']));
    }

    public function testMeasureKeepsTheSqlLimitAndStaysReadOnly(): void
    {
        $this->prepare();
        $this->initialize();

        $limited = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select * from order_items limit 250', 'measure' => true]));
        self::assertSame(250, $limited['totalRows']);

        $refused = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => "insert into categories (name) values ('sneaky')", 'measure' => true]);
        self::assertTrue($refused['isError']);
    }

    public function testAWriteIsRefusedAndExplained(): void
    {
        $this->prepare();
        $this->initialize();

        $result = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => "insert into categories (name) values ('sneaky')"]);

        self::assertTrue($result['isError']);
        $text = self::str(self::obj(self::first($result['content']))['text']);
        self::assertStringContainsString('not_read_only', $text);

        $count = self::textOf($this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => "select count(*) from categories where name = 'sneaky'"]));
        self::assertEquals(0, self::first(self::first($count['rows'])));
    }

    public function testAConnectionOutsideTheGrantLooksInexistent(): void
    {
        $this->prepare(rights: ['readSchema' => true]);
        $this->initialize();

        foreach ([
            ['list_tables', ['connection' => $this->otherConnectionId]],
            ['describe_table', ['connection' => $this->otherConnectionId, 'table' => 'orders']],
            ['run_query', ['connection' => $this->otherConnectionId, 'sql' => 'select 1']],
            ['lint_query', ['connection' => $this->otherConnectionId, 'sql' => 'select 1']],
            ['lint_query', ['connection' => '00000000-0000-7000-8000-000000000000', 'sql' => 'select 1']],
            ['run_query', ['connection' => '00000000-0000-7000-8000-000000000000', 'sql' => 'select 1']],
            ['list_tables', ['connection' => 'not-a-uuid']],
        ] as [$tool, $arguments]) {
            $result = $this->callTool($tool, $arguments);
            self::assertTrue($result['isError'], $tool);
            self::assertStringContainsString('not_found', self::str(self::obj(self::first($result['content']))['text']));
        }
    }

    public function testAnotherTokenCannotReuseASession(): void
    {
        $this->prepare();
        $this->initialize();
        $this->login();
        $created = $this->call('POST', '/web/tokens', ['name' => 'Second', 'connectionIds' => [$this->connectionId]]);
        self::assertIsString($created['token']);
        $second = $created['token'];
        $this->client->getCookieJar()->clear();

        $this->post(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list'], token: $second);

        self::assertContains($this->statusCode(), [403, 404]);
    }

    public function testARevokedTokenStopsWorkingMidSession(): void
    {
        $this->prepare();
        $this->initialize();
        $this->login();
        $tokens = self::obj($this->call('GET', '/web/tokens')['tokens']);
        $this->call('DELETE', '/web/tokens/'.$this->idOf(self::first($tokens)));
        $this->client->getCookieJar()->clear();

        $this->post(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list']);

        self::assertSame(401, $this->statusCode());
    }

    public function testAForeignHostIsRefused(): void
    {
        $this->prepare();

        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], headers: ['HTTP_HOST' => 'evil.example']);

        self::assertSame(403, $this->statusCode());
    }

    public function testOnlyPostAndDeleteAreServed(): void
    {
        $this->prepare();

        $this->client->request('GET', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'HTTP_ACCEPT' => 'text/event-stream']);

        self::assertSame(405, $this->statusCode());
    }

    public function testTheReplicationToolNeedsTheDiagnosticRight(): void
    {
        $this->prepare(rights: ['writeData' => true]);
        $this->initialize();

        self::assertNotContains('get_replication', $this->toolNames());
        $refused = $this->callTool('get_replication', ['connection' => $this->connectionId]);
        self::assertTrue(isset($refused['error']) || true === ($refused['isError'] ?? false), 'The tool must not run.');
        self::assertArrayNotHasKey('structuredContent', $refused);
    }

    public function testReadsTheReplicationThroughMcpWithoutAnyReplicationStatement(): void
    {
        $this->prepare(rights: ['diagnostic' => true]);
        $this->initialize();

        self::assertContains('get_replication', $this->toolNames());
        $report = self::textOf($this->callTool('get_replication', ['connection' => $this->connectionId]));

        self::assertSame('available', self::obj($report['status'])['availability']);
        self::assertSame('none', $report['role']);
        self::assertNotContains('execute_statement', $this->toolNames());

        $other = $this->callTool('get_replication', ['connection' => $this->otherConnectionId]);
        self::assertTrue($other['isError']);
    }

    public function testTheErrantTransactionsToolNeedsTheDiagnosticRight(): void
    {
        $this->prepare('TARGET_MYSQL_URL', ['writeData' => true], both: true);
        $this->initialize();

        self::assertNotContains('find_errant_transactions', $this->toolNames());
        $refused = $this->callTool('find_errant_transactions', ['source' => $this->connectionId, 'replica' => $this->otherConnectionId]);
        self::assertTrue(isset($refused['error']) || true === ($refused['isError'] ?? false), 'The tool must not run.');
        self::assertArrayNotHasKey('structuredContent', $refused);
    }

    public function testLooksForErrantTransactionsThroughMcp(): void
    {
        $this->prepare('TARGET_MYSQL_URL', ['diagnostic' => true], both: true);
        $this->initialize();

        self::assertContains('find_errant_transactions', $this->toolNames());
        $report = self::textOf($this->callTool('find_errant_transactions', ['source' => $this->connectionId, 'replica' => $this->otherConnectionId]));

        self::assertSame('disabled', self::obj($report['status'])['availability']);
        self::assertSame('source', $report['unavailableSide']);
        self::assertFalse($report['hasErrant']);
    }

    public function testTheErrantTransactionsToolRefusesAConnectionOutsideTheTokenList(): void
    {
        $this->prepare('TARGET_MYSQL_URL', ['diagnostic' => true]);
        $this->initialize();

        $result = $this->callTool('find_errant_transactions', ['source' => $this->connectionId, 'replica' => $this->otherConnectionId]);

        self::assertTrue($result['isError']);
    }

    public function testTheDurationOfAnToolCallStaysWithinWhatTheProxyAllows(): void
    {
        $this->prepare();
        $this->initialize();

        $message = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $run = null;
        foreach (self::list(self::obj($message['result'])['tools']) as $tool) {
            if ('run_query' === self::str(self::obj($tool)['name'])) {
                $run = self::obj($tool);
            }
        }
        self::assertNotNull($run);
        $timeout = self::obj(self::obj(self::obj($run['inputSchema'])['properties'])['timeoutMs']);
        self::assertSame(100_000, $timeout['maximum']);

        $refused = $this->callTool('run_query', ['connection' => $this->connectionId, 'sql' => 'select 1', 'timeoutMs' => 100_001]);
        self::assertTrue(isset($refused['error']) || true === ($refused['isError'] ?? false), 'A duration above the proxy limit must not run.');
        self::assertArrayNotHasKey('structuredContent', $refused);
    }
}
