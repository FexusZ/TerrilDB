import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, api } from '../api/client'
import { useRealtimeStore } from './realtime'
import { useSessionStore } from './session'

vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: vi.fn() }))

const mocked = vi.mocked(api)

class FakeEventSource {
  static instances: FakeEventSource[] = []
  static readonly CLOSED = 2
  readyState = 1
  closed = false
  onmessage: (() => void) | null = null
  onerror: (() => void) | null = null
  constructor(
    readonly url: string,
    readonly init?: { withCredentials?: boolean },
  ) {
    FakeEventSource.instances.push(this)
  }
  close(): void {
    this.closed = true
    this.readyState = FakeEventSource.CLOSED
  }
}

const GRANT = { enabled: true, url: '/.well-known/mercure', topic: '/terrildb/admin/account-requests' }

describe('realtime store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    mocked.mockReset()
    FakeEventSource.instances = []
    vi.stubGlobal('EventSource', FakeEventSource)
    vi.useFakeTimers()
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('listens to the administrators topic with the cookie the server just set', async () => {
    mocked.mockResolvedValueOnce(GRANT)

    await useRealtimeStore().start()

    expect(mocked).toHaveBeenCalledWith('GET', '/web/realtime')
    expect(FakeEventSource.instances).toHaveLength(1)
    expect(FakeEventSource.instances[0]?.url).toBe('/.well-known/mercure?match=%2Fterrildb%2Fadmin%2Faccount-requests')
    expect(FakeEventSource.instances[0]?.init).toEqual({ withCredentials: true })
  })

  it('stays quiet when the server has no real-time hub', async () => {
    mocked.mockResolvedValueOnce({ enabled: false })

    await useRealtimeStore().start()

    expect(FakeEventSource.instances).toHaveLength(0)
  })

  it('does not open a second stream when started twice', async () => {
    mocked.mockResolvedValue(GRANT)
    const realtime = useRealtimeStore()

    await realtime.start()
    await realtime.start()

    expect(FakeEventSource.instances).toHaveLength(1)
  })

  it('rereads the bell and tells the open screens when something changes', async () => {
    mocked.mockResolvedValueOnce(GRANT)
    const realtime = useRealtimeStore()
    const session = useSessionStore()
    const refresh = vi.spyOn(session, 'refreshRequestCounts').mockResolvedValue()
    await realtime.start()
    expect(realtime.changes).toBe(0)

    FakeEventSource.instances[0]?.onmessage?.()
    await flushPromises()

    expect(refresh).toHaveBeenCalledTimes(1)
    expect(realtime.changes).toBe(1)
  })

  it('asks for a fresh authorization after the stream is refused, not at once', async () => {
    mocked.mockResolvedValue(GRANT)
    const realtime = useRealtimeStore()
    await realtime.start()
    const first = FakeEventSource.instances[0]
    if (first === undefined) {
      throw new Error('no stream')
    }

    first.readyState = FakeEventSource.CLOSED
    first.onerror?.()
    expect(mocked).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(30_000)

    expect(first.closed).toBe(true)
    expect(mocked).toHaveBeenCalledTimes(2)
    expect(FakeEventSource.instances).toHaveLength(2)
  })

  it('lets the browser reconnect by itself when the stream only blinked', async () => {
    mocked.mockResolvedValue(GRANT)
    await useRealtimeStore().start()
    const first = FakeEventSource.instances[0]

    first?.onerror?.()
    await vi.advanceTimersByTimeAsync(60_000)

    expect(mocked).toHaveBeenCalledTimes(1)
    expect(first?.closed).toBe(false)
  })

  it('tries again later when the authorization cannot be obtained', async () => {
    mocked.mockRejectedValueOnce(new ApiError(500, 'internal_error')).mockResolvedValueOnce(GRANT)
    const realtime = useRealtimeStore()

    await realtime.start()
    expect(FakeEventSource.instances).toHaveLength(0)
    await vi.advanceTimersByTimeAsync(30_000)

    expect(FakeEventSource.instances).toHaveLength(1)
  })

  it('closes everything on stop and does not come back', async () => {
    mocked.mockResolvedValue(GRANT)
    const realtime = useRealtimeStore()
    await realtime.start()
    FakeEventSource.instances[0]?.close()
    FakeEventSource.instances[0]?.onerror?.()

    realtime.stop()
    await vi.advanceTimersByTimeAsync(120_000)

    expect(FakeEventSource.instances[0]?.closed).toBe(true)
    expect(mocked).toHaveBeenCalledTimes(1)
    mocked.mockResolvedValueOnce(GRANT)
    await realtime.start()
    expect(FakeEventSource.instances).toHaveLength(2)
  })
})
