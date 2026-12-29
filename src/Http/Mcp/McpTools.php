<?php

declare(strict_types=1);

namespace App\Http\Mcp;

use App\ApiToken\TokenConnections;
use App\Audit\AuditActor;
use App\Audit\AuditedDiagnostics;
use App\Audit\AuditedQueries;
use App\Audit\AuditedSchemaReads;
use App\Audit\AuditedScripts;
use App\Confirmation\WriteApproval;
use App\Connection\ConnectionManager;
use App\Connection\Exception\ConnectionNotFoundException;
use App\Core\Connection\ConnectionParameters;
use App\Core\Connection\Engine;
use App\Core\Connection\Exception\InvalidConnectionParametersException;
use App\Core\Diagnostics\DigestQuery;
use App\Core\Diagnostics\Masking;
use App\Core\Driver\TargetConnection;
use App\Core\Export\ExportFormat;
use App\Core\Query\Exception\InvalidQueryOptionsException;
use App\Core\Query\QueryMode;
use App\Core\Query\QueryOptions;
use App\Core\Query\Script\ScriptOptions;
use App\Entity\DatabaseConnection;
use App\Http\Api\ApiRequestAccess;
use App\Http\Json\BadRequestException;
use App\Http\Json\ConnectionPair;
use App\Http\Json\DiagnosticsPresenter;
use App\Http\Json\ErrorMapper;
use App\Http\Json\HealthInterval;
use App\Http\Json\PreparedWritePresenter;
use App\Http\Json\RequestTimeLimit;
use App\Http\Json\ResultPresenter;
use App\Http\Json\SchemaPresenter;
use App\Http\Json\ScriptPresenter;
use App\Http\Json\TargetSession;
use App\Http\Json\VariableQueryParser;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Exception\ToolCallException;
use Symfony\Component\Uid\Uuid;

/**
 * Les outils MCP : les mêmes opérations que l'API REST pour les connexions du jeton (lecture seule, sauf
 * `execute_statement`, que seuls les jetons qui ont un droit d'écriture voient). Un échec
 * est rendu à l'assistant comme une erreur d'outil (code stable, motif du refus), jamais comme un détail interne.
 */
final readonly class McpTools
{
    private const EXPORT_ROWS = 10_000;
    private const PREVIEW_ROWS = 100;

    public function __construct(
        private ApiRequestAccess $request,
        private ConnectionManager $connections,
        private TargetSession $targets,
        private AuditedQueries $queries,
        private ErrorMapper $errors,
        private TokenConnections $created,
        private AuditedDiagnostics $diagnostics,
        private RequestTimeLimit $limit,
        private WriteApproval $approval,
        private AuditedScripts $scripts,
        private Masking $masking,
        private AuditedSchemaReads $schemaReads,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function listConnections(): array
    {
        return $this->guard(function (): array {
            $access = $this->request->get();
            $granted = array_filter(
                $this->connections->list($access->user),
                static fn (DatabaseConnection $connection): bool => $access->token->allows($connection->getId()),
            );

            return ['connections' => array_values(array_map(
                static fn (DatabaseConnection $connection): array => ['id' => $connection->getId()->toRfc4122(), 'name' => $connection->getName(), 'engine' => $connection->getEngine()->value],
                $granted,
            ))];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listTables(string $connection): array
    {
        return $this->guard(fn (): array => [
            'tables' => array_map(SchemaPresenter::summary(...), $this->open($connection, static fn (TargetConnection $target): array => $target->introspector()->listTables())),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function describeTable(string $connection, string $table): array
    {
        return $this->guard(fn (): array => [
            'table' => SchemaPresenter::table(...$this->open($connection, static fn (TargetConnection $target): array => [$target->introspector()->describeTable($table), $target->streamsOf($table)])),
        ]);
    }

    /**
     * @return array<string, mixed>|CallToolResult
     */
    public function runQuery(string $connection, string $sql, ?int $maxRows = null, ?int $timeoutMs = null, ?string $format = null, ?bool $measure = null): array|CallToolResult
    {
        return $this->guard(function () use ($connection, $sql, $maxRows, $timeoutMs, $format, $measure): array|CallToolResult {
            $defaults = new QueryOptions();
            $measuring = $measure ?? false;
            $options = new QueryOptions(QueryMode::ReadOnly, $this->limit->timeout($timeoutMs, $defaults->timeoutMs), $this->request->get()->readRowLimit($measuring ? self::PREVIEW_ROWS : ($maxRows ?? $defaults->maxRows)), measure: $measuring);

            $result = $this->open($connection, fn (TargetConnection $target) => $this->queries->execute($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $sql, $options));

            return null === $format ? ResultPresenter::present($result) : CompactResult::render($result, ResultFormat::tryFrom($format) ?? throw new InvalidQueryOptionsException('The format is not supported.'));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function createConnection(string $name, string $engine, string $host, string $database, string $username, string $password, ?int $port = null): array
    {
        return $this->guard(function () use ($name, $engine, $host, $database, $username, $password, $port): array {
            $driver = Engine::tryFrom($engine) ?? throw new InvalidConnectionParametersException('The engine is not supported.');
            $connection = $this->created->create(
                $this->request->get(),
                $this->request->auditContext(AuditActor::Mcp),
                $name,
                $driver,
                new ConnectionParameters($host, $port ?? $driver->defaultPort(), $database, $username, $password),
            );

            return ['connection' => ['id' => $connection->getId()->toRfc4122(), 'name' => $connection->getName(), 'engine' => $connection->getEngine()->value]];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function executeStatement(string $connection, string $sql, ?bool $confirmed = null, ?int $maxRows = null, ?int $timeoutMs = null, ?string $confirmationToken = null): array
    {
        return $this->guard(function () use ($connection, $sql, $confirmed, $maxRows, $timeoutMs, $confirmationToken): array {
            $defaults = new QueryOptions();
            $options = $this->request->get()->writeOptions($this->limit->timeout($timeoutMs, $defaults->timeoutMs), $maxRows ?? $defaults->maxRows);

            return ResultPresenter::present($this->open($connection, function (TargetConnection $target) use ($connection, $sql, $options, $confirmed, $confirmationToken) {
                $context = $this->request->auditContext(AuditActor::Mcp);
                $this->approval->authorize($this->request->get(), $context, Uuid::fromString($connection), $target, $sql, $confirmationToken, $confirmed ?? false);

                return $this->queries->execute($context, Uuid::fromString($connection), $target, $sql, $options, $confirmed ?? false);
            }));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listTablets(string $connection): array
    {
        return $this->guard(function () use ($connection): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::tablets($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->tablets($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target)));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listMigrations(string $connection): array
    {
        return $this->guard(function () use ($connection): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::migrations($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->migrations($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target)));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listSessions(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::sessions($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->sessions($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listLocks(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::locks($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->locks($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listLogs(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();
            [$error, $slow] = $this->open($connection, fn (TargetConnection $target) => $this->diagnostics->logs($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet);

            return DiagnosticsPresenter::logs($error, $slow);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serverHealth(string $connection, ?int $seconds = null, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $seconds, $tablet): array {
            $this->request->get()->requireDiagnostic();
            $interval = HealthInterval::parse($seconds);

            return DiagnosticsPresenter::health($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->health($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $interval), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function topQueries(string $connection, ?string $order = null, ?int $limit = null, ?int $hours = null, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $order, $limit, $hours, $tablet): array {
            $this->request->get()->requireDiagnostic();
            $query = DigestQuery::fromInput($order, null === $limit ? null : (string) $limit, null === $hours ? null : (string) $hours);

            return DiagnosticsPresenter::statements($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->statements($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $query), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listAccounts(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::accounts($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->accounts($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function connectionEncryption(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::encryption($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->encryption($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listVariables(string $connection, ?string $search = null, ?bool $changedOnly = null, ?int $limit = null, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $search, $changedOnly, $limit, $tablet): array {
            $this->request->get()->requireDiagnostic();
            $query = VariableQueryParser::build($search, $changedOnly ? '1' : null, null === $limit ? null : (string) $limit);

            return DiagnosticsPresenter::variables($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->variables($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $query), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listDatabases(string $connection, ?bool $includeSystem = null): array
    {
        return $this->guard(function () use ($connection, $includeSystem): array {
            $access = $this->request->get();
            $access->requireReadSchema();
            $databases = $this->open($connection, fn (TargetConnection $target): array => $this->schemaReads->databases($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target));

            return ['default' => $this->targets->defaultDatabase($access->user, $access->key, Uuid::fromString($connection)), 'databases' => SchemaPresenter::databases($databases, $includeSystem ?? false)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function listSchemas(string $connection, ?string $database = null, ?bool $includeSystem = null): array
    {
        return $this->guard(function () use ($connection, $database, $includeSystem): array {
            $this->request->get()->requireReadSchema();
            $schemas = $this->open($connection, fn (TargetConnection $target): array => $this->schemaReads->schemas($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), '' === $database ? null : $database);

            return ['schemas' => SchemaPresenter::schemas($schemas, $includeSystem ?? false)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function exportQuery(string $connection, string $sql, string $format, ?int $maxRows = null, ?int $timeoutMs = null): array
    {
        return $this->guard(function () use ($connection, $sql, $format, $maxRows, $timeoutMs): array {
            $this->request->get()->requireExport();
            $kind = ExportFormat::tryFrom($format) ?? throw new BadRequestException('The format must be "csv" or "json".');
            $options = new QueryOptions(QueryMode::ReadOnly, $this->limit->timeout($timeoutMs, (new QueryOptions())->timeoutMs), $maxRows ?? self::EXPORT_ROWS);
            $result = $this->open($connection, fn (TargetConnection $target) => $this->queries->execute($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $sql, $options, extra: ['purpose' => 'export', 'format' => $kind->value]));

            return ['format' => $kind->value, 'truncated' => $result->truncated, 'content' => $kind->render($result)];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function auditConfig(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::configAudit($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->configAudit($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function prepareStatement(string $connection, string $sql): array
    {
        return $this->guard(fn (): array => PreparedWritePresenter::present(
            $this->open($connection, fn (TargetConnection $target) => $this->approval->prepare($this->request->get(), $this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $sql)),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function prepareScript(string $connection, string $script): array
    {
        return $this->guard(fn (): array => PreparedWritePresenter::script(
            $this->open($connection, fn (TargetConnection $target) => $this->approval->prepareScript($this->request->get(), $this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target, $script)),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function executeScript(string $connection, string $script, ?string $confirmationToken = null, ?bool $confirmed = null, ?bool $dryRun = null, ?int $timeoutMs = null): array
    {
        return $this->guard(function () use ($connection, $script, $confirmationToken, $confirmed, $dryRun, $timeoutMs): array {
            $options = new ScriptOptions(
                $this->request->get()->writeOptions(QueryOptions::MIN_TIMEOUT_MS, 1)->writes,
                $this->limit->timeout($timeoutMs, ScriptOptions::DEFAULT_TIMEOUT_MS),
                $dryRun ?? false,
            );

            $run = $this->open($connection, function (TargetConnection $target) use ($connection, $script, $options, $confirmationToken, $confirmed) {
                $context = $this->request->auditContext(AuditActor::Mcp);
                $this->approval->authorizeScript($this->request->get(), $context, Uuid::fromString($connection), $target, $script, $confirmationToken, $confirmed ?? false);

                return $this->scripts->execute($context, Uuid::fromString($connection), $target, $script, $options, $confirmed ?? false);
            });

            return ScriptPresenter::result($run->result, $run->executionId->toRfc4122());
        });
    }

    /**
     * @template T
     *
     * @param \Closure(TargetConnection): T $action
     *
     * @return T
     */
    private function open(string $connection, \Closure $action, ?string $database = null, ?string $schema = null, ?string $tablet = null): mixed
    {
        $access = $this->request->get();
        if (!Uuid::isValid($connection) || !$access->token->allows(Uuid::fromString($connection))) {
            throw ConnectionNotFoundException::create();
        }

        return $this->targets->with($access->user, $access->key, Uuid::fromString($connection), $action, $database, $schema, $tablet);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    private function guard(\Closure $action): mixed
    {
        try {
            return $action();
        } catch (\Throwable $error) {
            $mapped = $this->errors->map($error);
            if (null === $mapped) {
                throw new ToolCallException('internal_error', previous: $error);
            }

            throw new ToolCallException(json_encode(['error' => $mapped->code] + $mapped->extra, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), previous: $error);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getReplication(string $connection, ?string $tablet = null): array
    {
        return $this->guard(function () use ($connection, $tablet): array {
            $this->request->get()->requireDiagnostic();

            return DiagnosticsPresenter::replication($this->open($connection, fn (TargetConnection $target) => $this->diagnostics->replication($this->request->auditContext(AuditActor::Mcp), Uuid::fromString($connection), $target), null, null, $tablet), $this->masking->enabled);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function findErrantTransactions(string $source, string $replica): array
    {
        return $this->guard(function () use ($source, $replica): array {
            $this->request->get()->requireDiagnostic();
            [$sourceId, $replicaId] = ConnectionPair::of($source, $replica);

            return DiagnosticsPresenter::errantTransactions($this->open($source, fn (TargetConnection $s) => $this->open($replica, fn (TargetConnection $r) => $this->diagnostics->errantTransactions($this->request->auditContext(AuditActor::Mcp), $sourceId, $s, $replicaId, $r))));
        });
    }
}
