<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\ApiToken\TokenConnections;
use App\Audit\AuditActor;
use App\Audit\AuditedDiagnostics;
use App\Audit\AuditedQueries;
use App\Audit\AuditedSchemaReads;
use App\Audit\AuditedScripts;
use App\Confirmation\WriteApproval;
use App\Connection\ConnectionManager;
use App\Connection\Exception\ConnectionNotFoundException;
use App\Core\Diagnostics\Masking;
use App\Core\Driver\TargetConnection;
use App\Core\Export\ExportFormat;
use App\Core\Query\Exception\InvalidQueryOptionsException;
use App\Core\Query\QueryMode;
use App\Core\Query\QueryOptions;
use App\Core\Query\Script\ScriptOptions;
use App\Entity\DatabaseConnection;
use App\Http\Json\BadRequestException;
use App\Http\Json\ConnectionInput;
use App\Http\Json\ConnectionPair;
use App\Http\Json\DiagnosticsPresenter;
use App\Http\Json\DigestQueryParam;
use App\Http\Json\HealthInterval;
use App\Http\Json\JsonInput;
use App\Http\Json\PreparedWritePresenter;
use App\Http\Json\RequestTimeLimit;
use App\Http\Json\ResultPresenter;
use App\Http\Json\SchemaPresenter;
use App\Http\Json\ScriptPresenter;
use App\Http\Json\TargetSession;
use App\Http\Json\VariableQueryParser;
use App\Http\Web\DatabaseParam;
use App\Http\Web\TokenPresenter;
use App\Http\Web\UserPresenter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'API REST. Elle n'ouvre que les connexions listées sur le jeton, une connexion hors liste étant indiscernable
 * d'une connexion inexistante. `/query` reste en lecture seule pour tous les jetons (aucune confirmation ne lève un
 * refus du garde) ; `/execute` écrit, dans les seuls droits du jeton et avec confirmation explicite du destructif.
 */
final readonly class ApiController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];
    private const EXPORT_ROWS = 10_000;

    public function __construct(
        private ApiRequestAccess $request,
        private ConnectionManager $connections,
        private TargetSession $targets,
        private AuditedQueries $queries,
        private TokenConnections $created,
        private AuditedDiagnostics $diagnostics,
        private RequestTimeLimit $limit,
        private WriteApproval $approval,
        private AuditedScripts $scripts,
        private Masking $masking,
        private AuditedSchemaReads $schemaReads,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/v1/token', methods: ['GET'])]
    public function token(): JsonResponse
    {
        $access = $this->request->get();

        return new JsonResponse(['token' => TokenPresenter::present($access->token), 'user' => UserPresenter::present($access->user)]);
    }

    #[Route('/api/v1/connections', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $access = $this->request->get();
        $granted = array_filter(
            $this->connections->list($access->user),
            static fn (DatabaseConnection $connection): bool => $access->token->allows($connection->getId()),
        );

        return new JsonResponse(['connections' => array_values(array_map(
            static fn (DatabaseConnection $connection): array => ['id' => $connection->getId()->toRfc4122(), 'name' => $connection->getName(), 'engine' => $connection->getEngine()->value],
            $granted,
        ))]);
    }

    #[Route('/api/v1/connections', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        [$name, $engine, $parameters] = ConnectionInput::read(JsonInput::fromRequest($request), null);
        $connection = $this->created->create($this->request->get(), $this->request->auditContext(AuditActor::Api), $name, $engine, $parameters);

        return new JsonResponse(['connection' => ['id' => $connection->getId()->toRfc4122(), 'name' => $connection->getName(), 'engine' => $connection->getEngine()->value]], 201);
    }

    #[Route('/api/v1/connections/{id}/tables', requirements: self::ID, methods: ['GET'])]
    public function tables(string $id): JsonResponse
    {
        $tables = $this->open($id, static fn (TargetConnection $target): array => $target->introspector()->listTables());

        return new JsonResponse(['tables' => array_map(SchemaPresenter::summary(...), $tables)]);
    }

    #[Route('/api/v1/connections/{id}/tables/{name}', requirements: self::ID + ['name' => '.+'], methods: ['GET'])]
    public function table(string $id, string $name): JsonResponse
    {
        [$table, $streams] = $this->open($id, static fn (TargetConnection $target): array => [$target->introspector()->describeTable($name), $target->streamsOf($name)]);

        return new JsonResponse(['table' => SchemaPresenter::table($table, $streams)]);
    }

    #[Route('/api/v1/connections/{id}/query', requirements: self::ID, methods: ['POST'])]
    public function query(string $id, Request $request): JsonResponse
    {
        $input = JsonInput::fromRequest($request);
        $sql = $input->string('sql');
        $mode = $input->optionalString('mode');
        if (null !== $mode && QueryMode::ReadOnly->value !== $mode) {
            throw new InvalidQueryOptionsException('The API only runs read-only queries.');
        }
        $defaults = new QueryOptions();
        $options = new QueryOptions(
            QueryMode::ReadOnly,
            $this->limit->timeout($input->optionalInt('timeoutMs'), $defaults->timeoutMs),
            $this->request->get()->readRowLimit($input->optionalInt('maxRows', $defaults->maxRows) ?? $defaults->maxRows),
        );

        $result = $this->open($id, fn (TargetConnection $target) => $this->queries->execute($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $sql, $options));

        return new JsonResponse(ResultPresenter::present($result));
    }

    #[Route('/api/v1/connections/{id}/execute', requirements: self::ID, methods: ['POST'])]
    public function execute(string $id, Request $request): JsonResponse
    {
        $input = JsonInput::fromRequest($request);
        $sql = $input->string('sql');
        $confirmed = $input->bool('confirmed', false);
        $defaults = new QueryOptions();
        $options = $this->request->get()->writeOptions(
            $this->limit->timeout($input->optionalInt('timeoutMs'), $defaults->timeoutMs),
            $input->optionalInt('maxRows', $defaults->maxRows) ?? $defaults->maxRows,
        );

        $confirmation = $input->optionalString('confirmationToken');

        $result = $this->open($id, function (TargetConnection $target) use ($id, $sql, $options, $confirmed, $confirmation) {
            $context = $this->request->auditContext(AuditActor::Api);
            $this->approval->authorize($this->request->get(), $context, Uuid::fromString($id), $target, $sql, $confirmation, $confirmed);

            return $this->queries->execute($context, Uuid::fromString($id), $target, $sql, $options, $confirmed);
        });

        return new JsonResponse(ResultPresenter::present($result));
    }

    /**
     * Les bases que le compte voit sur le serveur (celles du moteur sont masquées sauf `?system=1`). Réservé au droit `readSchema`.
     */
    #[Route('/api/v1/connections/{id}/databases', requirements: self::ID, methods: ['GET'])]
    public function databases(string $id, Request $request): JsonResponse
    {
        $access = $this->request->get();
        $access->requireReadSchema();
        $databases = $this->open($id, fn (TargetConnection $target): array => $this->schemaReads->databases($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target));
        $default = $this->targets->defaultDatabase($access->user, $access->key, Uuid::fromString($id));

        return new JsonResponse(['default' => $default, 'databases' => SchemaPresenter::databases($databases, self::withSystem($request))]);
    }

    /**
     * Les schémas d'une base (PostgreSQL ; 501 ailleurs), `?database=` pour une autre base. Réservé au droit `readSchema`.
     */
    #[Route('/api/v1/connections/{id}/schemas', requirements: self::ID, methods: ['GET'])]
    public function schemas(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireReadSchema();
        $schemas = $this->open($id, fn (TargetConnection $target): array => $this->schemaReads->schemas($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), DatabaseParam::fromQuery($request));

        return new JsonResponse(['schemas' => SchemaPresenter::schemas($schemas, self::withSystem($request))]);
    }

    /**
     * Exporte le résultat d'une lecture en CSV ou JSON (10 000 lignes par défaut, 100 000 au plus). Réservé au droit `export` ;
     * même garde, lecture seule et audit que `/query`.
     */
    #[Route('/api/v1/connections/{id}/export', requirements: self::ID, methods: ['POST'])]
    public function export(string $id, Request $request): Response
    {
        $this->request->get()->requireExport();
        $input = JsonInput::fromRequest($request);
        $sql = $input->string('sql');
        $format = ExportFormat::tryFrom($input->string('format')) ?? throw new BadRequestException('The format must be "csv" or "json".');
        $defaults = new QueryOptions();
        $options = new QueryOptions(
            QueryMode::ReadOnly,
            $this->limit->timeout($input->optionalInt('timeoutMs'), $defaults->timeoutMs),
            $input->optionalInt('maxRows', self::EXPORT_ROWS) ?? self::EXPORT_ROWS,
        );

        $result = $this->open($id, fn (TargetConnection $target) => $this->queries->execute($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $sql, $options, extra: ['purpose' => 'export', 'format' => $format->value]));

        $headers = [
            'Content-Type' => $format->contentType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('terrildb-export-%s.%s', $this->clock->now()->format('Ymd-His'), $format->value)),
        ];
        if ($result->truncated) {
            $headers['X-TerrilDB-Truncated'] = '1';
        }

        return new Response($format->render($result, $input->bool('bom', false)), Response::HTTP_OK, $headers);
    }

    private static function withSystem(Request $request): bool
    {
        return \in_array($request->query->get('system'), ['1', 'true'], true);
    }

    /**
     * Ce que chaque source de supervision peut lire pour cette connexion. Réservé aux jetons qui ont le droit `diagnostic`.
     */
    #[Route('/api/v1/connections/{id}/diagnostics', requirements: self::ID, methods: ['GET'])]
    public function diagnostics(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $capabilities = $this->open($id, fn (TargetConnection $target): array => $this->diagnostics->capabilities($target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(['capabilities' => DiagnosticsPresenter::capabilities($capabilities)]);
    }

    /**
     * Les tablets que vtgate sait viser (Vitess) : de quoi choisir celui dont on lit les autres thèmes (`?tablet=<alias>`). 501 hors Vitess.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/tablets', requirements: self::ID, methods: ['GET'])]
    public function tablets(string $id): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $tablets = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->tablets($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target));

        return new JsonResponse(DiagnosticsPresenter::tablets($tablets));
    }

    /**
     * Les migrations de DDL en ligne (Vitess), lecture seule ; chaque action offerte porte son instruction `ALTER VITESS_MIGRATION`, qui
     * s'exécute par `prepare` puis `execute` (droit structure, confirmation habituelle). 501 hors Vitess.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/migrations', requirements: self::ID, methods: ['GET'])]
    public function migrations(string $id): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->migrations($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target));

        return new JsonResponse(DiagnosticsPresenter::migrations($report));
    }

    /**
     * Les sessions en cours sur le serveur de la connexion, en lecture seule, textes de requêtes masqués puis raccourcis.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/sessions', requirements: self::ID, methods: ['GET'])]
    public function sessions(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->sessions($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::sessions($report));
    }

    /**
     * Les transactions ouvertes et qui bloque qui sur le serveur de la connexion, en lecture seule : aucune instruction d'arrêt.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/locks', requirements: self::ID, methods: ['GET'])]
    public function locks(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->locks($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::locks($report));
    }

    /**
     * Comptes, rôles et privilèges du serveur, avec l'audit de sécurité : lecture seule, jamais une empreinte de mot de passe.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/accounts', requirements: self::ID, methods: ['GET'])]
    public function accounts(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->accounts($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::accounts($report));
    }

    /**
     * Si la connexion de TerrilDB vers la cible est chiffrée (protocole, suite) : une observation, rien ne change.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/encryption', requirements: self::ID, methods: ['GET'])]
    public function encryption(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $encryption = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->encryption($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::encryption($encryption));
    }

    /**
     * Journal d'erreurs (MySQL) et requêtes lentes en table (MySQL, MariaDB) du serveur de la connexion, en lecture seule, les 200
     * lignes les plus récentes, textes masqués puis raccourcis. L'état de chaque source dit si elle est éteinte, refusée ou sans objet.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/logs', requirements: self::ID, methods: ['GET'])]
    public function logs(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        [$error, $slow] = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->logs($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::logs($error, $slow));
    }

    /**
     * Santé du serveur sur un intervalle (`?seconds=`, 1 à 30, 5 par défaut) : deux relevés de compteurs, des taux par seconde et des
     * repères. Aucun historique ; la requête dure l'intervalle.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/health', requirements: self::ID, methods: ['GET'])]
    public function health(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $seconds = HealthInterval::parse($request->query->get('seconds'));
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->health($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $seconds), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::health($report));
    }

    /**
     * Les requêtes les plus coûteuses du serveur de la connexion, par empreinte : texte normalisé, jamais les valeurs.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/queries', requirements: self::ID, methods: ['GET'])]
    public function queries(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $query = DigestQueryParam::fromQuery($request);
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->statements($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $query), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::statements($report));
    }

    /**
     * Les variables de configuration du serveur de la connexion, en lecture seule : aucun SET, la valeur d'un secret jamais servie.
     * Paramètres `q` (morceau de nom), `changed` (1 = seulement celles qui diffèrent du défaut), `limit` (1 à 500).
     */
    #[Route('/api/v1/connections/{id}/diagnostics/variables', requirements: self::ID, methods: ['GET'])]
    public function variables(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $query = VariableQueryParser::fromRequest($request);
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->variables($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $query), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::variables($report));
    }

    /**
     * Audit de la configuration du serveur de la connexion : des règles sur les variables lues, chacune avec sa gravité, son
     * explication, la valeur recommandée et une suggestion à lire (jamais exécutée). Aucun SET.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/config-audit', requirements: self::ID, methods: ['GET'])]
    public function configAudit(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->configAudit($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::configAudit($report));
    }

    /**
     * Première étape d'une écriture : juge l'instruction sans l'exécuter et rend un jeton de confirmation, lié à ce texte exact,
     * à cette connexion et à ce jeton d'API, à usage unique et valable cinq minutes.
     */
    #[Route('/api/v1/connections/{id}/prepare', requirements: self::ID, methods: ['POST'])]
    public function prepare(string $id, Request $request): JsonResponse
    {
        $sql = JsonInput::fromRequest($request)->string('sql');

        $prepared = $this->open($id, fn (TargetConnection $target) => $this->approval->prepare($this->request->get(), $this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $sql));

        return new JsonResponse(PreparedWritePresenter::present($prepared));
    }

    /**
     * Un script entier, en deux temps TOUJOURS (même pour un jeton « une seule étape ») : `script/prepare` juge chaque instruction
     * avec les droits du jeton et rend UN jeton de confirmation lié au texte exact ; `script/execute` l'exige.
     */
    #[Route('/api/v1/connections/{id}/script/prepare', requirements: self::ID, methods: ['POST'])]
    public function prepareScript(string $id, Request $request): JsonResponse
    {
        $script = JsonInput::fromRequest($request)->string('script');

        $prepared = $this->open($id, fn (TargetConnection $target) => $this->approval->prepareScript($this->request->get(), $this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target, $script));

        return new JsonResponse(PreparedWritePresenter::script($prepared));
    }

    #[Route('/api/v1/connections/{id}/script/execute', requirements: self::ID, methods: ['POST'])]
    public function executeScript(string $id, Request $request): JsonResponse
    {
        $input = JsonInput::fromRequest($request);
        $script = $input->string('script');
        $confirmed = $input->bool('confirmed', false);
        $confirmation = $input->optionalString('confirmationToken');
        $options = new ScriptOptions(
            $this->request->get()->writeOptions(QueryOptions::MIN_TIMEOUT_MS, 1)->writes,
            $this->limit->timeout($input->optionalInt('timeoutMs'), ScriptOptions::DEFAULT_TIMEOUT_MS),
            $input->bool('dryRun', false),
        );

        $run = $this->open($id, function (TargetConnection $target) use ($id, $script, $options, $confirmed, $confirmation) {
            $context = $this->request->auditContext(AuditActor::Api);
            $this->approval->authorizeScript($this->request->get(), $context, Uuid::fromString($id), $target, $script, $confirmation, $confirmed);

            return $this->scripts->execute($context, Uuid::fromString($id), $target, $script, $options, $confirmed);
        });

        return new JsonResponse(ScriptPresenter::result($run->result, $run->executionId->toRfc4122()));
    }

    /**
     * @template T
     *
     * @param \Closure(TargetConnection): T $action
     *
     * @return T
     */
    private function open(string $id, \Closure $action, ?string $database = null, ?string $schema = null, ?string $tablet = null): mixed
    {
        $access = $this->request->get();
        $connectionId = Uuid::fromString($id);
        if (!$access->token->allows($connectionId)) {
            throw ConnectionNotFoundException::create();
        }

        return $this->targets->with($access->user, $access->key, $connectionId, $action, $database, $schema, $tablet);
    }

    /**
     * L'état de la réplication du serveur de la connexion (rôle, fils, retard, dernière erreur, alertes), en lecture seule : aucune
     * instruction de réplication (START, STOP, CHANGE) n'est jamais envoyée.
     */
    #[Route('/api/v1/connections/{id}/diagnostics/replication', requirements: self::ID, methods: ['GET'])]
    public function replication(string $id, Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        $report = $this->open($id, fn (TargetConnection $target) => $this->diagnostics->replication($this->request->auditContext(AuditActor::Api), Uuid::fromString($id), $target), null, null, DatabaseParam::tabletFromQuery($request));

        return new JsonResponse(DiagnosticsPresenter::replication($report, $this->masking->enabled));
    }

    /**
     * Transactions errantes entre deux connexions du jeton, de même moteur : `source` et `replica`. Lecture seule, droit `diagnostic`.
     */
    #[Route('/api/v1/diagnostics/errant-transactions', methods: ['GET'])]
    public function errantTransactions(Request $request): JsonResponse
    {
        $this->request->get()->requireDiagnostic();
        [$source, $replica] = ConnectionPair::fromQuery($request);
        $report = $this->open($source->toRfc4122(), fn (TargetConnection $s) => $this->open($replica->toRfc4122(), fn (TargetConnection $r) => $this->diagnostics->errantTransactions($this->request->auditContext(AuditActor::Api), $source, $s, $replica, $r)));

        return new JsonResponse(DiagnosticsPresenter::errantTransactions($report));
    }
}
