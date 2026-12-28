import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import App from './App.vue'
import { api } from './api/client'
import type { User } from './api/types'
import { useRealtimeStore } from './stores/realtime'
import { useSessionStore } from './stores/session'

vi.mock('./api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('./api/client')>()), api: vi.fn() }))

const mocked = vi.mocked(api)
const alice: User = { id: '1', username: 'alice', email: 'a@exemple.test', role: 'admin', recoveryPhrase: false, totpEnabled: false, recoveryCodesLeft: 0, createdAt: '2026-11-01T10:00:00+00:00' }

async function mountApp(user: User | null) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.user = user
  const realtime = useRealtimeStore()
  const start = vi.spyOn(realtime, 'start').mockResolvedValue()
  const stop = vi.spyOn(realtime, 'stop').mockImplementation(() => undefined)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<p />' } }] })
  await router.push('/')
  const wrapper = mount(App, { global: { plugins: [pinia, router] } })
  await flushPromises()

  return { wrapper, session, start, stop }
}

describe('App', () => {
  beforeEach(() => {
    mocked.mockReset()
    mocked.mockResolvedValue({ pending: 0, reattempts: 0, total: 0 })
    vi.useFakeTimers()
  })
  afterEach(() => vi.useRealTimers())

  it('opens the real-time stream and reads the bell for an administrator', async () => {
    const { start } = await mountApp(alice)

    expect(start).toHaveBeenCalledTimes(1)
    expect(mocked).toHaveBeenCalledWith('GET', '/web/account-requests/count')
  })

  it('keeps a slow periodic reading as a safety net', async () => {
    await mountApp(alice)
    mocked.mockClear()

    await vi.advanceTimersByTimeAsync(300_000)

    expect(mocked).toHaveBeenCalledWith('GET', '/web/account-requests/count')
  })

  it('does nothing for a member', async () => {
    const { start } = await mountApp({ ...alice, role: 'member' })
    await vi.advanceTimersByTimeAsync(600_000)

    expect(start).not.toHaveBeenCalled()
    expect(mocked).not.toHaveBeenCalled()
  })

  it('closes the stream when the user leaves', async () => {
    const { session, stop } = await mountApp(alice)

    session.user = null
    await flushPromises()

    expect(stop).toHaveBeenCalled()
  })
})
