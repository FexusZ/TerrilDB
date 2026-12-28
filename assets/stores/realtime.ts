import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api } from '../api/client'
import { useSessionStore } from './session'

interface RealtimeGrant {
  enabled: boolean
  url?: string
  topic?: string
}

const RETRY_MS = 30_000

/**
 * Flux temps réel des administrateurs (Mercure) : le serveur pose un cookie d'abonnement (GET /web/realtime) puis le navigateur
 * écoute le sujet des demandes de compte. Un message ne porte aucune information : la cloche est relue et les écrans ouverts
 * sont prévenus par `changes`. Tout est facultatif : sans hub, ou en cas de panne, l'interface continue avec sa relecture
 * périodique. Une autorisation expirée (le flux est alors fermé par le navigateur) est redemandée après un délai.
 */
export const useRealtimeStore = defineStore('realtime', () => {
  const changes = ref(0)
  let source: EventSource | null = null
  let retry: ReturnType<typeof setTimeout> | null = null
  let running = false

  function clearRetry(): void {
    if (retry !== null) {
      clearTimeout(retry)
      retry = null
    }
  }

  function closeSource(): void {
    source?.close()
    source = null
  }

  function scheduleRetry(): void {
    clearRetry()
    if (running) {
      retry = setTimeout(() => void connect(), RETRY_MS)
    }
  }

  async function connect(): Promise<void> {
    retry = null
    closeSource()
    let grant: RealtimeGrant
    try {
      grant = await api<RealtimeGrant>('GET', '/web/realtime')
    } catch {
      scheduleRetry()

      return
    }
    if (!running || !grant.enabled || grant.url === undefined || grant.topic === undefined) {
      return
    }

    const stream = new EventSource(`${grant.url}?match=${encodeURIComponent(grant.topic)}`, { withCredentials: true })
    stream.onmessage = () => {
      void useSessionStore().refreshRequestCounts()
      changes.value++
    }
    stream.onerror = () => {
      // Un simple raté de réseau : le navigateur se reconnecte seul. Fermé pour de bon (jeton expiré ou refusé) : nouvelle autorisation.
      if (stream.readyState === EventSource.CLOSED) {
        scheduleRetry()
      }
    }
    source = stream
  }

  async function start(): Promise<void> {
    if (running) {
      return
    }
    running = true
    await connect()
  }

  function stop(): void {
    running = false
    clearRetry()
    closeSource()
  }

  return { changes, start, stop }
})
