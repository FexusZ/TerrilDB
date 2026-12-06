import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError, api } from '../api/client'
import type { AccountRequestInfo } from '../api/types'
import { useRealtimeStore } from '../stores/realtime'
import { useSessionStore } from '../stores/session'
import AccountRequestsView from './AccountRequestsView.vue'

vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: vi.fn() }))

const mocked = vi.mocked(api)
const bob: AccountRequestInfo = { id: 'r1', username: 'bob', email: 'bob@exemple.test', createdAt: '2026-11-01T10:00:00+00:00', status: 'pending', note: null, reattempts: 0, reattemptUnseen: false, reattemptsCapped: false, emailVerified: true }
const carol: AccountRequestInfo = { id: 'r2', username: 'carol', email: 'carol@exemple.test', createdAt: '2026-11-02T10:00:00+00:00', status: 'pending', note: null, reattempts: 0, reattemptUnseen: false, reattemptsCapped: false, emailVerified: true }
const dave: AccountRequestInfo = { id: 'r3', username: 'dave', email: 'dave@exemple.test', createdAt: '2026-11-03T10:00:00+00:00', status: 'rejected', note: 'Inconnu de l’équipe', reattempts: 2, reattemptUnseen: true, reattemptsCapped: false, emailVerified: true }
const erin: AccountRequestInfo = { ...bob, id: 'r4', username: 'erin', email: 'erin@exemple.test', emailVerified: false }
const admin = { id: '1', username: 'alice', email: 'a@exemple.test', role: 'admin' as const, recoveryPhrase: false, totpEnabled: false, recoveryCodesLeft: 0, createdAt: '2026-10-01T10:00:00+00:00' }

async function mountView(list: AccountRequestInfo[] | ApiError = [bob, carol]) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().user = admin
  if (list instanceof ApiError) {
    mocked.mockRejectedValueOnce(list)
  } else {
    mocked.mockResolvedValueOnce({ requests: list })
  }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ['connections', 'security', 'login', 'account-requests', 'workspace-home'].map((name) => ({ path: `/${name}`, name, component: { template: '<p />' } })),
  })
  await router.push('/account-requests')
  const wrapper = mount(AccountRequestsView, { global: { plugins: [pinia, router] }, attachTo: document.body })
  await flushPromises()

  return wrapper
}

describe('AccountRequestsView', () => {
  beforeEach(() => mocked.mockReset())

  it('lists the requests with who asked and when', async () => {
    const wrapper = await mountView()

    expect(mocked).toHaveBeenCalledWith('GET', '/web/account-requests')
    const rows = wrapper.findAll('li.request')
    expect(rows).toHaveLength(2)
    expect(rows[0]?.text()).toContain('bob')
    expect(rows[0]?.text()).toContain('bob@exemple.test')
    expect(rows[0]?.text()).toMatch(/2026/)
    wrapper.unmount()
  })

  it('says when nobody is waiting', async () => {
    const wrapper = await mountView([])

    expect(wrapper.text()).toContain('Aucune demande')
    wrapper.unmount()
  })

  it('accepts a request and removes it from the list', async () => {
    const wrapper = await mountView()
    mocked.mockResolvedValueOnce(undefined)

    await wrapper.get('li.request button.approve').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r1/approve')
    const rows = wrapper.findAll('li.request')
    expect(rows).toHaveLength(1)
    expect(rows[0]?.text()).toContain('carol')
    wrapper.unmount()
  })

  it('asks before refusing, then refuses', async () => {
    const wrapper = await mountView()

    await wrapper.get('li.request button.reject').trigger('click')
    expect(wrapper.get('[role="dialog"]').text()).toContain('bob')
    mocked.mockResolvedValueOnce(undefined)
    await wrapper.get('button.confirm').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r1/reject', {})
    expect(wrapper.findAll('li.request')).toHaveLength(2)
    expect(wrapper.findAll('li.request')[0]?.text()).toContain('Refusée')
    wrapper.unmount()
  })

  it('sends the note written for the refusal and shows it afterwards', async () => {
    const wrapper = await mountView()

    await wrapper.get('li.request button.reject').trigger('click')
    await wrapper.get('[role="dialog"] textarea').setValue('Pas de lien avec le projet')
    mocked.mockResolvedValueOnce(undefined)
    await wrapper.get('button.confirm').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r1/reject', { note: 'Pas de lien avec le projet' })
    expect(wrapper.findAll('li.request')[0]?.text()).toContain('Pas de lien avec le projet')
    wrapper.unmount()
  })

  it('shows a refused request with its note, its retries and what can be done about it', async () => {
    const wrapper = await mountView([dave])

    const row = wrapper.get('li.request')
    expect(row.text()).toContain('Refusée')
    expect(row.text()).toContain('Inconnu de l’équipe')
    expect(row.get('.retry').text()).toContain('2')
    expect(row.find('button.reject').exists()).toBe(false)
    expect(row.find('button.approve').exists()).toBe(true)
    expect(row.find('button.delete').exists()).toBe(true)
    wrapper.unmount()
  })

  it('dismisses the alert about a retry without touching the account', async () => {
    const wrapper = await mountView([dave])
    mocked.mockResolvedValueOnce(undefined)

    await wrapper.get('li.request button.dismiss').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r3/dismiss')
    expect(wrapper.find('li.request button.dismiss').exists()).toBe(false)
    expect(wrapper.find('li.request').exists()).toBe(true)
    wrapper.unmount()
  })

  it('asks before deleting a request, then removes it from the list', async () => {
    const wrapper = await mountView([dave, bob])

    await wrapper.get('li.request button.delete').trigger('click')
    expect(wrapper.get('[role="dialog"]').text()).toContain('dave')
    mocked.mockResolvedValueOnce(undefined)
    await wrapper.get('button.confirm').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('DELETE', '/web/account-requests/r3')
    expect(wrapper.findAll('li.request')).toHaveLength(1)
    wrapper.unmount()
  })

  it('lets a refused request be accepted after all', async () => {
    const wrapper = await mountView([dave])
    mocked.mockResolvedValueOnce(undefined)

    await wrapper.get('li.request button.approve').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r3/approve')
    expect(wrapper.find('li.request').exists()).toBe(false)
    wrapper.unmount()
  })

  it('keeps the bell counter of the session in step with the decisions', async () => {
    const wrapper = await mountView([bob, dave])
    const session = useSessionStore()
    expect(session.requestCounts).toEqual({ pending: 1, reattempts: 1, total: 2 })
    mocked.mockResolvedValueOnce(undefined)

    await wrapper.findAll('li.request button.approve')[0]?.trigger('click')
    await flushPromises()

    expect(session.requestCounts).toEqual({ pending: 0, reattempts: 1, total: 1 })
    wrapper.unmount()
  })

  it('keeps the request when the refusal is cancelled', async () => {
    const wrapper = await mountView()

    await wrapper.get('li.request button.reject').trigger('click')
    await wrapper.get('button.cancel').trigger('click')

    expect(wrapper.findAll('li.request')).toHaveLength(2)
    expect(mocked).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('shows why the list could not be loaded', async () => {
    const wrapper = await mountView(new ApiError(403, 'forbidden'))

    expect(wrapper.get('[role="alert"]').text()).toContain('administrateur')
    wrapper.unmount()
  })

  it('shows an error when a decision fails and keeps the request', async () => {
    const wrapper = await mountView()
    mocked.mockRejectedValueOnce(new ApiError(404, 'not_found'))

    await wrapper.get('li.request button.approve').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
    expect(wrapper.findAll('li.request')).toHaveLength(2)
    wrapper.unmount()
  })

  it('says when a refused person has used up their retries', async () => {
    const wrapper = await mountView([{ ...dave, reattempts: 5, reattemptUnseen: false, reattemptsCapped: true }])

    const retry = wrapper.get('li.request .retry')
    expect(retry.text()).toContain('5')
    expect(retry.text()).toContain('ignorées')
    wrapper.unmount()
  })

  it('does not mention a limit before it is reached', async () => {
    const wrapper = await mountView([dave])

    expect(wrapper.get('li.request .retry').text()).not.toContain('ignorées')
    wrapper.unmount()
  })

  it('keeps requests whose address is not confirmed in their own tab, next to the confirmed ones', async () => {
    const wrapper = await mountView([bob, erin])

    const tabs = wrapper.findAll('[role="tab"]')
    expect(tabs.map((tab) => tab.text())).toEqual(['Adresse validée (1)', 'Adresse non validée (1)'])
    expect(tabs[0]?.attributes('aria-selected')).toBe('true')
    expect(wrapper.findAll('li.request').map((row) => row.text())).toEqual([expect.stringContaining('bob')])

    await tabs[1]?.trigger('click')

    expect(tabs[1]?.attributes('aria-selected')).toBe('true')
    const rows = wrapper.findAll('li.request')
    expect(rows).toHaveLength(1)
    expect(rows[0]?.text()).toContain('erin')
    expect(rows[0]?.text()).toContain('adresse non confirmée')
    wrapper.unmount()
  })

  it('says which tab is empty', async () => {
    const wrapper = await mountView([bob])

    await wrapper.findAll('[role="tab"]')[1]?.trigger('click')

    expect(wrapper.text()).toContain('Aucune demande')
    wrapper.unmount()
  })

  it('does not count unconfirmed requests in the bell', async () => {
    const wrapper = await mountView([bob, erin])

    expect(useSessionStore().requestCounts?.pending).toBe(1)
    wrapper.unmount()
  })

  it('still lets an administrator decide on an unconfirmed request', async () => {
    const wrapper = await mountView([erin])
    await wrapper.findAll('[role="tab"]')[1]?.trigger('click')
    mocked.mockResolvedValueOnce(undefined)

    await wrapper.get('li.request button.approve').trigger('click')
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('POST', '/web/account-requests/r4/approve')
    wrapper.unmount()
  })

  it('rereads the list by itself when the server announces a change', async () => {
    const wrapper = await mountView([bob])
    mocked.mockResolvedValueOnce({ requests: [bob, carol] })

    useRealtimeStore().changes++
    await flushPromises()

    expect(mocked).toHaveBeenLastCalledWith('GET', '/web/account-requests')
    expect(wrapper.findAll('li.request')).toHaveLength(2)
    wrapper.unmount()
  })
})
