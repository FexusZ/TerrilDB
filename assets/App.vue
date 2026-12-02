<script setup lang="ts">
import { onBeforeUnmount, watch } from 'vue'
import { useRealtimeStore } from './stores/realtime'
import { useSessionStore } from './stores/session'

const session = useSessionStore()
const realtime = useRealtimeStore()
// Filet de sécurité seulement : le flux temps réel (Mercure) prévient aussitôt, la relecture couvre un hub absent ou en panne.
const REFRESH_MS = 300_000

// La cloche des demandes de compte (administrateurs) : lue à l'arrivée de l'utilisateur, écoute du flux temps réel, relecture lente.
let timer: ReturnType<typeof setInterval> | null = null
watch(
  () => session.user?.id,
  () => {
    if (timer !== null) {
      clearInterval(timer)
      timer = null
    }
    realtime.stop()
    if (session.user?.role === 'admin') {
      void session.refreshRequestCounts()
      void realtime.start()
      timer = setInterval(() => void session.refreshRequestCounts(), REFRESH_MS)
    }
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  realtime.stop()
  if (timer !== null) {
    clearInterval(timer)
  }
})
</script>

<template>
  <RouterView />
</template>
