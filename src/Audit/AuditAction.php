<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * Ce qui est journalisé. Chaque valeur est « catégorie.verbe » : la catégorie sert de filtre.
 */
enum AuditAction: string
{
    case AccountRegistered = 'account.registered';
    case AccountDisabled = 'account.disabled';
    case AccountEnabled = 'account.enabled';
    case AdminTokenRevoked = 'admin.token_revoked';
    /** Le jeton d'un AUTRE administrateur, révoqué après confirmation explicite : tracé à part. */
    case AdminAdministratorTokenRevoked = 'admin.administrator_token_revoked';
    case AccountRequested = 'account.requested';
    case AccountApproved = 'account.approved';
    case AccountRejected = 'account.rejected';
    case AccountDeleted = 'account.deleted';
    case AccountEmailVerified = 'account.email_verified';
    case AccountRetried = 'account.retried';
    case AccountBlocked = 'account.blocked';
    case AccountRetryIgnored = 'account.retry_ignored';
    case LoginSuccess = 'login.success';
    case LoginFailure = 'login.failure';
    case LoginThrottled = 'login.throttled';
    case LogoutDone = 'logout.done';
    case PasswordChanged = 'password.changed';
    case PasswordChangeFailed = 'password.failed';
    case TotpEnabled = 'totp.enabled';
    case TotpDisabled = 'totp.disabled';
    case RecoveryRegenerated = 'recovery.regenerated';
    case RecoveryUsed = 'recovery.used';
    case PhraseCreated = 'phrase.created';
    case PhraseRemoved = 'phrase.removed';
    case PhraseUsed = 'phrase.used';
    case PhraseFailed = 'phrase.failed';
    case ConnectionCreated = 'connection.created';
    case ConnectionUpdated = 'connection.updated';
    case ConnectionDeleted = 'connection.deleted';
    case TokenCreated = 'token.created';
    case TokenRefreshed = 'token.refreshed';
    case TokenRevoked = 'token.revoked';
    case InvitationCreated = 'invitation.created';
    case InvitationRevoked = 'invitation.revoked';
    case QueryExecuted = 'query.executed';
    case QueryRefused = 'query.refused';
    case QueryFailed = 'query.failed';
    /** Une écriture jugée par `prepare`, sans exécution : le jeton de confirmation n'est jamais journalisé. */
    case QueryPrepared = 'query.prepared';
    case QueryLinted = 'query.linted';
    /** Une exécution de script détachée est lancée (nombre d'instructions et empreinte du texte, jamais le texte) : la trace existe même si le processus meurt en route. */
    case ScriptStarted = 'script.started';
    case TargetForbidden = 'target.forbidden';
    case TunnelFailed = 'target.tunnel_failed';
    case SchemaChanged = 'schema.changed';
    case SchemaChangeFailed = 'schema.failed';
    case DataChanged = 'data.changed';
    case DataChangeFailed = 'data.failed';
    case DiagnosticRead = 'diagnostic.read';
    case SchemaRead = 'schema.read';

    /**
     * Actions faites PAR un administrateur sur le compte ou le jeton d'un autre : le journal d'administration les rassemble.
     */
    public function isAdministration(): bool
    {
        return match ($this) {
            self::AccountDisabled, self::AccountEnabled, self::AdminTokenRevoked, self::AdminAdministratorTokenRevoked => true,
            default => false,
        };
    }

    public function category(): string
    {
        return explode('.', $this->value)[0];
    }
}
