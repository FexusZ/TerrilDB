<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '../api/client'
import { messageFor } from '../api/errors'
import type { AccountRequestInfo } from '../api/types'
import AppButton from '../components/AppButton.vue'
import AppHeader from '../components/AppHeader.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import { useRealtimeStore } from '../stores/realtime'
import { useSessionStore } from '../stores/session'
import { formatDate } from '../utils/format'

const NOTE_MAX = 500

const session = useSessionStore()
const realtime = useRealtimeStore()
const items = ref<AccountRequestInfo[]>([])
const loaded = ref(false)
const error = ref<string | null>(null)
const busy = ref<string | null>(null)
const toReject = ref<AccountRequestInfo | null>(null)
const toDelete = ref<AccountRequestInfo | null>(null)
const note = ref('')
const tab = ref<'verified' | 'unverified'>('verified')
const verified = computed(() => items.value.filter((item) => item.emailVerified))
const unverified = computed(() => items.value.filter((item) => !item.emailVerified))
const shown = computed(() => (tab.value === 'verified' ? verified.value : unverified.value))
const tabs = computed(() => [
  { id: 'verified' as const, label: `Adresse validée (${String(verified.value.length)})` },
  { id: 'unverified' as const, label: `Adresse non validée (${String(unverified.value.length)})` },
])

/** La cloche suit la liste affichée : pas besoin de la relire après chaque décision. */
function syncCounts(): void {
  const pending = items.value.filter((item) => item.status === 'pending' && item.emailVerified).length
  const reattempts = items.value.filter((item) => item.status === 'rejected' && item.reattemptUnseen).length
  session.requestCounts = { pending, reattempts, total: pending + reattempts }
}

async function load(): Promise<void> {
  try {
    items.value = (await api<{ requests: AccountRequestInfo[] }>('GET', '/web/account-requests')).requests
    syncCounts()
  } catch (failure) {
    error.value = messageFor(failure)
  } finally {
    loaded.value = true
  }
}

onMounted(load)
// Une demande arrive ou un autre administrateur décide : la liste affichée se relit seule.
watch(() => realtime.changes, () => void load())

async function act(request: AccountRequestInfo, run: () => Promise<void>, apply: () => void): Promise<void> {
  error.value = null
  busy.value = request.id
  try {
    await run()
    apply()
    syncCounts()
  } catch (failure) {
    error.value = messageFor(failure)
  } finally {
    busy.value = null
  }
}

const approve = (request: AccountRequestInfo): Promise<void> =>
  act(
    request,
    () => api('POST', `/web/account-requests/${request.id}/approve`),
    () => {
      items.value = items.value.filter((item) => item.id !== request.id)
    },
  )

const dismiss = (request: AccountRequestInfo): Promise<void> =>
  act(
    request,
    () => api('POST', `/web/account-requests/${request.id}/dismiss`),
    () => {
      items.value = items.value.map((item) => (item.id === request.id ? { ...item, reattemptUnseen: false } : item))
    },
  )

function askReject(request: AccountRequestInfo): void {
  note.value = ''
  toReject.value = request
}

async function reject(): Promise<void> {
  const request = toReject.value
  const text = note.value.trim()
  toReject.value = null
  if (request !== null) {
    await act(
      request,
      () => api('POST', `/web/account-requests/${request.id}/reject`, text === '' ? {} : { note: text }),
      () => {
        items.value = items.value.map((item) => (item.id === request.id ? { ...item, status: 'rejected', note: text === '' ? null : text, reattemptUnseen: false } : item))
      },
    )
  }
}

async function remove(): Promise<void> {
  const request = toDelete.value
  toDelete.value = null
  if (request !== null) {
    await act(
      request,
      () => api('DELETE', `/web/account-requests/${request.id}`),
      () => {
        items.value = items.value.filter((item) => item.id !== request.id)
      },
    )
  }
}
</script>

<template>
  <AppHeader />
  <main class="page">
    <nav aria-label="Fil d’Ariane" class="crumbs">
      <RouterLink :to="{ name: 'connections' }">Mes connexions</RouterLink> / <RouterLink :to="{ name: 'security' }">Sécurité du compte</RouterLink> / Demandes de compte
    </nav>
    <div class="title">
      <h1>Demandes de compte</h1>
      <p>
        Ces personnes ont demandé un compte sans invitation. Tant que vous ne l’avez pas accepté, leur compte ne peut ouvrir aucune session.
        Une demande refusée est gardée avec votre note : si la personne redemande, aucun compte n’est créé et vous en êtes averti. Supprimez-la pour libérer l’adresse e-mail et le nom
        (par exemple après une erreur de saisie). Cinq refus depuis une même adresse IP bloquent les nouvelles demandes de cette adresse.
      </p>
    </div>

    <p v-if="error" class="error" role="alert">{{ error }}</p>

    <div class="tabs" role="tablist" aria-label="Adresse e-mail des demandes">
      <button v-for="item in tabs" :key="item.id" type="button" role="tab" :aria-selected="tab === item.id" :class="{ on: tab === item.id }" @click="tab = item.id">{{ item.label }}</button>
    </div>
    <p v-if="tab === 'unverified'" class="hint">
      Ces personnes n’ont pas encore suivi le lien envoyé à l’adresse saisie : rien ne prouve qu’elle leur appartient. Elles ne sonnent pas la cloche tant qu’elles ne l’ont pas fait ; vous pouvez
      tout de même décider. Sans courrier configuré sur ce serveur, aucune confirmation n’est demandée.
    </p>

    <section class="panel">
      <p v-if="loaded && shown.length === 0 && !error" class="empty">Aucune demande dans cet onglet.</p>
      <ul v-else>
        <li v-for="request in shown" :key="request.id" class="request">
          <div>
            <p class="name">
              {{ request.username }}
              <span class="state" :class="request.status">{{ request.status === 'pending' ? 'En attente' : 'Refusée' }}</span>
              <span v-if="!request.emailVerified" class="state unverified">adresse non confirmée</span>
            </p>
            <p class="meta">{{ request.email }} · demandé le {{ formatDate(request.createdAt) }}</p>
            <p v-if="request.note" class="note">Note : {{ request.note }}</p>
            <p v-if="request.reattempts > 0" class="retry" :class="{ unseen: request.reattemptUnseen }">
              A redemandé {{ request.reattempts }} fois après le refus{{ request.reattemptUnseen ? ' (non lu)' : '' }}.{{ request.reattemptsCapped ? ' Limite atteinte : les nouvelles tentatives sont ignorées.' : '' }}
            </p>
          </div>
          <div class="row">
            <AppButton class="approve" small variant="primary" :busy="busy === request.id" :aria-label="`Accepter ${request.username}`" @click="approve(request)">Accepter</AppButton>
            <AppButton v-if="request.status === 'pending'" class="reject" small variant="danger" :disabled="busy === request.id" :aria-label="`Refuser ${request.username}`" @click="askReject(request)">Refuser</AppButton>
            <AppButton v-if="request.status === 'rejected' && request.reattemptUnseen" class="dismiss" small variant="ghost" :disabled="busy === request.id" :aria-label="`Marquer comme lu pour ${request.username}`" @click="dismiss(request)">Marquer comme lu</AppButton>
            <AppButton v-if="request.status === 'rejected'" class="delete" small variant="danger" :disabled="busy === request.id" :aria-label="`Supprimer la demande de ${request.username}`" @click="toDelete = request">Supprimer</AppButton>
          </div>
        </li>
      </ul>
    </section>

    <ConfirmDialog
      v-if="toReject"
      :title="`Refuser la demande de « ${toReject.username} » ?`"
      message="Le compte reste refusé et ne peut pas se connecter. Si la personne redemande, vous serez averti sans qu’un compte soit créé."
      confirm-label="Refuser"
      danger
      @confirm="reject"
      @cancel="toReject = null"
    >
      <label class="note-field">
        Note de contexte (facultative, visible des administrateurs seulement)
        <textarea v-model="note" rows="3" :maxlength="NOTE_MAX" />
      </label>
    </ConfirmDialog>
    <ConfirmDialog
      v-if="toDelete"
      :title="`Supprimer la demande de « ${toDelete.username} » ?`"
      message="Le compte refusé est supprimé : son adresse e-mail et son nom redeviennent libres, et la personne pourra refaire une demande normale."
      confirm-label="Supprimer"
      danger
      @confirm="remove"
      @cancel="toDelete = null"
    />
  </main>
</template>

<style scoped>
.page { max-width: 760px; margin: 0 auto; padding: 28px 24px 64px; display: flex; flex-direction: column; gap: 20px; }
.crumbs { font-size: 13px; color: var(--mut); }
.title { display: flex; flex-direction: column; gap: 6px; }
h1 { font-size: 24px; font-weight: 700; }
.title p, .meta, .empty { color: var(--mut); font-size: 13px; }
.panel { padding: 18px 20px; border-radius: 8px; border: 1px solid var(--line); background: var(--s1); }
ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.request { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 12px; border-radius: var(--radius); border: 1px solid var(--line); background: var(--s2); }
.name { font-weight: 500; }
.row { display: flex; gap: 8px; flex-wrap: wrap; }
.state { margin-left: 8px; padding: 1px 8px; border-radius: 10px; font-size: 11px; font-weight: 500; border: 1px solid var(--line); color: var(--mut); }
.state.pending { color: var(--acc); border-color: var(--acc-line); background: var(--acc-bg); }
.state.unverified { color: var(--mut); }
.state.rejected { color: var(--bad); border-color: var(--bad-line); background: var(--bad-bg); }
.tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); }
.tabs button { padding: 8px 14px; background: none; border: none; border-bottom: 2px solid transparent; color: var(--mut); font: inherit; cursor: pointer; }
.tabs button.on { color: var(--fg); border-bottom-color: var(--acc); }
.hint { font-size: 13px; color: var(--mut); }
.note, .retry { font-size: 13px; color: var(--mut); }
.retry.unseen { color: var(--bad); font-weight: 500; }
.note-field { display: flex; flex-direction: column; gap: 6px; font-size: 13px; color: var(--mut); }
.note-field textarea { resize: vertical; padding: 8px 10px; border-radius: var(--radius); border: 1px solid var(--line); background: var(--s2); color: var(--fg); font: inherit; }
.error { padding: 10px 12px; border-radius: var(--radius); background: var(--bad-bg); border: 1px solid var(--bad-line); color: var(--bad); font-size: 13px; }
</style>
