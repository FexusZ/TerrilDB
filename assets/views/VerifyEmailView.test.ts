import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError, api } from '../api/client'
import VerifyEmailView from './VerifyEmailView.vue'

vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: vi.fn() }))

const mocked = vi.mocked(api)

async function mountView(path = '/verify-email?token=ver_abc') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/verify-email', name: 'verify-email', component: VerifyEmailView },
      { path: '/login', name: 'login', component: { template: '<p />' } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(VerifyEmailView, { global: { plugins: [pinia, router] } })
  await flushPromises()

  return wrapper
}

describe('VerifyEmailView', () => {
  beforeEach(() => mocked.mockReset())

  it('confirms the address with the link token and explains what happens next', async () => {
    mocked.mockResolvedValueOnce({ status: 'verified' })

    const wrapper = await mountView()

    expect(mocked).toHaveBeenCalledWith('POST', '/web/verify-email', { token: 'ver_abc' })
    expect(wrapper.text()).toContain('Adresse confirmée')
    expect(wrapper.text()).toContain('administrateur')
  })

  it('says so when the link is not valid', async () => {
    mocked.mockRejectedValueOnce(new ApiError(422, 'invalid_verification', {}))

    const wrapper = await mountView()

    expect(wrapper.get('[role="alert"]').text()).toContain('lien')
  })

  it('does not call the server without a token', async () => {
    const wrapper = await mountView('/verify-email')

    expect(mocked).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alert"]').text()).toContain('lien')
  })
})
