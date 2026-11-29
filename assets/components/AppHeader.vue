<script setup lang="ts">
import { useRouter } from 'vue-router'
import { useActivityStore } from '../stores/activity'
import { useConnectionsStore } from '../stores/connections'
import { useSessionStore } from '../stores/session'
import { useThemeStore, type ThemeMode } from '../stores/theme'
import { useTreeStore } from '../stores/tree'
import { useTokensStore } from '../stores/tokens'
import { useWorkspaceStore } from '../stores/workspace'
import AppButton from './AppButton.vue'
import BrandMark from './BrandMark.vue'
import LockIcon from './LockIcon.vue'
import { computed } from 'vue'

const session = useSessionStore()
const router = useRouter()
const theme = useThemeStore()

const bellLabel = computed(() => {
  const counts = session.requestCounts
  if (counts === null || counts.total === 0) {
    return 'Demandes de compte : aucune en attente'
  }
  const parts: string[] = []
  if (counts.pending > 0) {
    parts.push(`${String(counts.pending)} ${counts.pending > 1 ? 'nouvelles demandes' : 'nouvelle demande'}`)
  }
  if (counts.reattempts > 0) {
    parts.push(`${String(counts.reattempts)} ${counts.reattempts > 1 ? 'nouvelles tentatives' : 'nouvelle tentative'} après refus`)
  }

  return `Demandes de compte : ${parts.join(', ')}`
})

const THEME_LABELS: Record<ThemeMode, string> = { system: 'automatique (suit le système)', light: 'clair', dark: 'sombre' }
const THEME_ICONS: Record<ThemeMode, string> = { system: '◐', light: '☀', dark: '☾' }

async function logout(): Promise<void> {
  await session.logout()
  useConnectionsStore().reset()
  useActivityStore().reset()
  useTokensStore().reset()
  useWorkspaceStore().close()
  useTreeStore().reset()
  await router.push({ name: 'login' })
}
</script>

<template>
  <header class="top">
    <div class="left">
      <RouterLink :to="{ name: 'workspace-home' }" class="home" aria-label="Espace de travail"><BrandMark :size="24" /></RouterLink>
      <slot name="left" />
    </div>
    <div class="right">
      <button class="theme" type="button" :aria-label="`Thème : ${THEME_LABELS[theme.mode]}. Changer.`" :title="`Thème : ${THEME_LABELS[theme.mode]}`" @click="theme.cycle()">{{ THEME_ICONS[theme.mode] }}</button>
      <RouterLink v-if="session.user?.role === 'admin'" to="/security/requests" class="bell" :aria-label="bellLabel" :title="bellLabel">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9" /><path d="M13.7 21a2 2 0 0 1-3.4 0" /></svg>
        <span v-if="session.requestCounts !== null && session.requestCounts.total > 0" class="count">{{ session.requestCounts.total }}</span>
      </RouterLink>
      <span class="chip"><LockIcon :size="12" />Session déverrouillée</span>
      <RouterLink :to="{ name: 'security' }" class="user">
        <span class="avatar" aria-hidden="true">{{ session.user?.username.slice(0, 1).toUpperCase() }}</span>
        <span>{{ session.user?.username }}</span>
      </RouterLink>
      <AppButton small variant="ghost" @click="logout">Déconnexion</AppButton>
    </div>
  </header>
</template>

<style scoped>
.top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; min-height: 56px; padding: 8px 24px; border-bottom: 1px solid var(--line); background: var(--s1); }
.left, .right { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
.theme { width: 30px; height: 30px; border-radius: 50%; border: 1px solid var(--line); background: var(--s2); color: var(--fg); font-size: 14px; line-height: 1; cursor: pointer; }
.theme:hover { background: var(--s3); }
.bell { position: relative; width: 30px; height: 30px; border-radius: 50%; border: 1px solid var(--line); background: var(--s2); color: var(--fg); display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
.bell:hover { background: var(--s3); }
.count { position: absolute; top: -6px; right: -6px; min-width: 16px; height: 16px; padding: 0 4px; border-radius: 8px; background: var(--acc); color: var(--bg); font-size: 11px; font-weight: 600; line-height: 16px; text-align: center; }
.home { color: var(--fg); text-decoration: none; }
.chip { display: inline-flex; align-items: center; gap: 6px; height: 24px; padding: 0 10px; border-radius: 12px; border: 1px solid var(--acc-line); background: var(--acc-bg); color: var(--acc); font-size: 12px; }
.user { display: flex; align-items: center; gap: 10px; color: var(--fg); text-decoration: none; }
.avatar { width: 30px; height: 30px; border-radius: 50%; background: var(--s3); border: 1px solid var(--line); display: inline-flex; align-items: center; justify-content: center; font-weight: 600; font-size: 13px; }
</style>
