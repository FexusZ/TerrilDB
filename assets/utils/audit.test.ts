import { describe, expect, it } from 'vitest'
import type { AuditEntry } from '../api/types'
import { ACTIVITY_FILTERS, actorLabel, describeEvent } from './audit'

const entry = (action: string, details: Record<string, unknown> = {}, extra: Partial<AuditEntry> = {}): AuditEntry => ({
  id: '1', occurredAt: '2026-11-01T10:00:00+00:00', action, category: action.split('.')[0] ?? '', outcome: 'success', actor: 'web', ip: null, subjectId: null, tokenId: null, details, ...extra,
})

describe('audit labels', () => {
  it('describes sign-ins and security changes in French', () => {
    expect(describeEvent(entry('login.success'))).toBe('Connexion')
    expect(describeEvent(entry('login.failure', { reason: 'invalid_credentials' }, { outcome: 'failed' }))).toContain('Échec de connexion')
    expect(describeEvent(entry('login.failure', { reason: 'invalid_second_factor' }, { outcome: 'failed' }))).toContain('code')
    expect(describeEvent(entry('login.throttled', {}, { outcome: 'refused' }))).toContain('bloquées')
    expect(describeEvent(entry('password.changed'))).toBe('Mot de passe modifié')
    expect(describeEvent(entry('totp.enabled'))).toContain('activée')
    expect(describeEvent(entry('recovery.used'))).toContain('récupération')
  })

  it('names the connection or token concerned', () => {
    expect(describeEvent(entry('connection.created', { name: 'Production' }))).toBe('Connexion « Production » créée')
    expect(describeEvent(entry('connection.deleted', { name: 'Blog' }))).toBe('Connexion « Blog » supprimée')
    expect(describeEvent(entry('token.created', { name: 'Assistant' }))).toBe('Jeton « Assistant » créé')
    expect(describeEvent(entry('token.revoked'))).toBe('Jeton révoqué')
    expect(describeEvent(entry('token.refreshed', { name: 'Assistant' }))).toBe('Jeton « Assistant » actualisé')
    expect(describeEvent(entry('account.requested'))).toBe('Demande de compte déposée')
    expect(describeEvent(entry('account.approved'))).toBe('Demande de compte acceptée')
    expect(describeEvent(entry('account.rejected'))).toBe('Demande de compte refusée')
    expect(describeEvent(entry('target.forbidden', { host: '127.0.0.1' }))).toBe('Adresse réservée aux administrateurs refusée : 127.0.0.1')
    expect(describeEvent(entry('target.forbidden'))).toBe('Adresse réservée aux administrateurs refusée')
    expect(describeEvent(entry('target.forbidden', { host: 'bastion.exemple.test', port: 22, via: 'jump' }))).toBe('Rebond SSH refusé : bastion.exemple.test:22')
    expect(describeEvent(entry('target.tunnel_failed', { host: 'bastion.exemple.test', port: 22, reason: 'host_key_changed' }))).toBe('Rebond SSH en échec : bastion.exemple.test:22 (empreinte de la clé d’hôte changée)')
    expect(describeEvent(entry('target.tunnel_failed', { host: 'b', port: 22, reason: '<x>' }))).toBe('Rebond SSH en échec : b:22')
    expect(describeEvent(entry('target.tunnel_failed'))).toBe('Rebond SSH en échec')
    expect(describeEvent(entry('phrase.created'))).toBe('Phrase de récupération créée')
    expect(describeEvent(entry('phrase.removed'))).toBe('Phrase de récupération retirée')
    expect(describeEvent(entry('phrase.used'))).toBe('Mot de passe réinitialisé avec la phrase de récupération')
    expect(describeEvent(entry('phrase.failed'))).toBe('Phrase de récupération refusée')
    expect(describeEvent(entry('invitation.created'))).toBe('Invitation créée')
    expect(describeEvent(entry('invitation.revoked'))).toBe('Invitation révoquée')
    expect(describeEvent(entry('account.disabled'))).toBe('Compte désactivé')
    expect(describeEvent(entry('account.enabled'))).toBe('Compte réactivé')
    expect(describeEvent(entry('admin.token_revoked'))).toBe('Jeton d’un autre compte révoqué')
    expect(describeEvent(entry('admin.administrator_token_revoked'))).toBe('Jeton d’un autre administrateur révoqué')
  })

  it('tells a query that ran from one that was refused or failed', () => {
    expect(describeEvent(entry('query.executed'))).toBe('Requête exécutée')
    expect(describeEvent(entry('query.refused', { reason: 'not_read_only' }, { outcome: 'refused' }))).toContain('refusée')
    expect(describeEvent(entry('query.prepared', { decision: 'needs_confirmation' }))).toContain('préparée')
    expect(describeEvent(entry('query.failed', { reason: 'timeout' }, { outcome: 'failed' }))).toContain('délai')
    expect(describeEvent(entry('query.failed', { reason: 'engine_error' }, { outcome: 'failed' }))).toContain('erreur')
  })

  it('describes a lint request', () => {
    expect(describeEvent(entry('query.linted', { findings: 2 }))).toBe('Conseils de requête demandés (2)')
    expect(describeEvent(entry('query.linted', { findings: 0 }))).toBe('Conseils de requête demandés (aucun)')
  })

  it('describes a change of structure, and what went wrong', () => {
    expect(describeEvent(entry('schema.changed', { table: 'orders', statements: 2 }))).toBe('Structure de « orders » modifiée (2 instructions)')
    expect(describeEvent(entry('schema.changed', { table: 'orders', statements: 1 }))).toBe('Structure de « orders » modifiée (1 instruction)')
    expect(describeEvent(entry('schema.failed', { table: 'orders', applied: 0 }, { outcome: 'failed' }))).toBe('Modification de la structure de « orders » refusée par la base')
    expect(describeEvent(entry('schema.failed', { table: 'orders', applied: 2 }, { outcome: 'failed' }))).toBe('Modification de la structure de « orders » interrompue : 2 instructions déjà appliquées')
    expect(ACTIVITY_FILTERS.map((f) => f.value)).toContain('schema')
  })

  it('describes a read of the server diagnostics without its content', () => {
    expect(describeEvent(entry('diagnostic.read', { topic: 'sessions', engine: 'mysql', status: 'available', rows: 3 }))).toBe('Supervision lue : sessions')
    expect(describeEvent(entry('diagnostic.read', { topic: 'sessions' }, { outcome: 'failed' }))).toBe('Lecture de la supervision en échec : sessions')
    expect(ACTIVITY_FILTERS.map((f) => f.value)).toContain('diagnostic')
  })

  it('describes a read of the database or schema list without its content', () => {
    expect(describeEvent(entry('schema.read', { topic: 'databases', engine: 'mysql', rows: 4 }))).toBe('Liste des bases lue')
    expect(describeEvent(entry('schema.read', { topic: 'schemas', engine: 'postgresql', rows: 2 }))).toBe('Liste des schémas lue')
  })

  it('does not break on an action it does not know', () => {
    expect(describeEvent(entry('something.new'))).toBe('something.new')
  })

  it('names the door an action came through', () => {
    expect(actorLabel('web')).toBe('Interface')
    expect(actorLabel('api')).toBe('API')
    expect(actorLabel('mcp')).toBe('MCP')
    expect(actorLabel('system')).toBe('Système')
  })

  it('offers filters that match the server categories', () => {
    expect(ACTIVITY_FILTERS.map((filter) => filter.value)).toEqual(['', 'login', 'password', 'totp', 'phrase', 'connection', 'token', 'target', 'invitation', 'account', 'admin', 'query', 'schema', 'diagnostic'])
  })

  it('says a script was started in the background with its number of statements', () => {
    expect(describeEvent(entry('script.started', { statements: 3 }))).toBe('Script lancé en arrière-plan (3 instructions)')
    expect(describeEvent(entry('script.started', { statements: 1 }))).toBe('Script lancé en arrière-plan (1 instruction)')
  })
})
