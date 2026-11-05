<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api } from '../api/client'
import { messageFor } from '../api/errors'
import type { AccountRequestInfo } from '../api/types'
import AppButton from '../components/AppButton.vue'
import AppHeader from '../components/AppHeader.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import { formatDate } from '../utils/format'

const items = ref<AccountRequestInfo[]>([])
const loaded = ref(false)
const error = ref<string | null>(null)
const busy = ref<string | null>(null)
const toReject = ref<AccountRequestInfo | null>(null)

onMounted(async () => {
  try {
    items.value = (await api<{ requests: AccountRequestInfo[] }>('GET', '/web/account-requests')).requests
  } catch (failure) {
    error.value = messageFor(failure)
  } finally {
    loaded.value = true
  }
})

async function decide(request: AccountRequestInfo, decision: 'approve' | 'reject'): Promise<void> {
  error.value = null
  busy.value = request.id
  try {
    await api('POST', `/web/account-requests/${request.id}/${decision}`)
    items.value = items.value.filter((item) => item.id !== request.id)
  } catch (failure) {
    error.value = messageFor(failure)
  } finally {
    busy.value = null
  }
}

async function reject(): Promise<void> {
  const request = toReject.value
  toReject.value = null
  if (request !== null) {
    await decide(request, 'reject')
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
      <p>Ces personnes ont demandé un compte sans invitation. Tant que vous ne l’avez pas accepté, leur compte ne peut ouvrir aucune session. Refuser une demande supprime le compte.</p>
    </div>

    <p v-if="error" class="error" role="alert">{{ error }}</p>

    <section class="panel">
      <p v-if="loaded && items.length === 0 && !error" class="empty">Aucune demande en attente.</p>
      <ul v-else>
        <li v-for="request in items" :key="request.id" class="request">
          <div>
            <p class="name">{{ request.username }}</p>
            <p class="meta">{{ request.email }} · demandé le {{ formatDate(request.createdAt) }}</p>
          </div>
          <div class="row">
            <AppButton class="approve" small variant="primary" :busy="busy === request.id" :aria-label="`Accepter ${request.username}`" @click="decide(request, 'approve')">Accepter</AppButton>
            <AppButton class="reject" small variant="danger" :disabled="busy === request.id" :aria-label="`Refuser ${request.username}`" @click="toReject = request">Refuser</AppButton>
          </div>
        </li>
      </ul>
    </section>

    <ConfirmDialog
      v-if="toReject"
      :title="`Refuser la demande de « ${toReject.username} » ?`"
      message="Le compte est supprimé. La personne pourra refaire une demande."
      confirm-label="Refuser"
      danger
      @confirm="reject"
      @cancel="toReject = null"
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
.row { display: flex; gap: 8px; }
.error { padding: 10px 12px; border-radius: var(--radius); background: var(--bad-bg); border: 1px solid var(--bad-line); color: var(--bad); font-size: 13px; }
</style>
