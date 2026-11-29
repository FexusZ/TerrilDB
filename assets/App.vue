<script setup lang="ts">
import { onBeforeUnmount, watch } from 'vue'
import { useSessionStore } from './stores/session'

const session = useSessionStore()
const REFRESH_MS = 60_000

// La cloche des demandes de compte (administrateurs) : lue à l'arrivée de l'utilisateur, puis régulièrement.
let timer: ReturnType<typeof setInterval> | null = null
watch(
  () => session.user?.id,
  () => {
    if (timer !== null) {
      clearInterval(timer)
      timer = null
    }
    if (session.user?.role === 'admin') {
      void session.refreshRequestCounts()
      timer = setInterval(() => void session.refreshRequestCounts(), REFRESH_MS)
    }
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  if (timer !== null) {
    clearInterval(timer)
  }
})
</script>

<template>
  <RouterView />
</template>
