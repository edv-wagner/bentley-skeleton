import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

import * as usersApi from '@/api/admin/users'
import type { AdminUser } from '@/api/admin/users'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

import { refusal, stubs } from './listRefusals.helpers'
import UsersListView from './UsersListView.vue'

/**
 * What the user list does when the server refuses a row action.
 *
 * It used to toast the refusal and nothing else, so the row kept showing a state the server had
 * just said was not true (an account that was gone, a status that had already changed), and an
 * erase confirmation stayed open over the toast that explained why it was refused. The server's
 * `detail` stays English and is shown as it is.
 */
vi.mock('@/api/admin/users', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/admin/users')>()),
  listUsers: vi.fn(),
  changeUserStatus: vi.fn(),
  eraseUser: vi.fn(),
  createUser: vi.fn(),
}))

const user = (id: string, username: string, status: AdminUser['status'] = 'active'): AdminUser => ({
  id,
  username,
  status,
  lockedUntil: null,
  createdAt: '2026-01-01T00:00:00+00:00',
})

const page = (items: AdminUser[]) => ({ items, page: 1, perPage: 25, total: items.length })

describe('UsersListView refusals', () => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let wrapper: any

  const toasts = () => useToast().toasts.value
  const button = (label: string) =>
    wrapper.findAll('button').find((b: { text: () => string }) => b.text().includes(label))

  async function open() {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/admin/users', name: 'admin-users', component: { template: '<div />' } },
        { path: '/admin/users/:id', name: 'admin-user', component: { template: '<div />' } },
      ],
    })
    await router.push('/admin/users')
    wrapper = mount(UsersListView, { global: { plugins: [router], stubs } })
    await flushPromises()
  }

  beforeEach(() => {
    vi.clearAllMocks()
    useToast().toasts.value = []
    setActivePinia(createPinia())
    useAuthStore().user = {
      id: 'admin-id',
      username: 'admin',
      roles: [],
      permissions: ['user.read', 'user.create', 'user.update', 'user.delete'],
      mfaEnrolled: false,
      mfaRequired: false,
    }
    vi.mocked(usersApi.listUsers).mockResolvedValue(page([user('u1', 'erika')]))
  })

  afterEach(() => {
    wrapper?.unmount()
  })

  it('reloads the list after a refused status change, and shows the server text', async () => {
    vi.mocked(usersApi.changeUserStatus).mockRejectedValue(refusal(409, 'This would leave the installation without an active super administrator.'))
    await open()
    expect(usersApi.listUsers).toHaveBeenCalledTimes(1)

    await button('Sperren').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual([
      'This would leave the installation without an active super administrator.',
    ])
    expect(usersApi.listUsers).toHaveBeenCalledTimes(2)
  })

  it('shows what the reload found: the account that was refused as gone is no longer listed', async () => {
    vi.mocked(usersApi.changeUserStatus).mockRejectedValue(refusal(404, 'User not found.'))
    await open()
    expect(wrapper.text()).toContain('erika')
    vi.mocked(usersApi.listUsers).mockResolvedValue(page([]))

    await button('Sperren').trigger('click')
    await flushPromises()

    expect(wrapper.text()).not.toContain('erika')
  })

  it('reloads without a skeleton and keeps the rows when the reload itself fails', async () => {
    vi.mocked(usersApi.changeUserStatus).mockRejectedValue(refusal(409, 'Refused.'))
    await open()
    vi.mocked(usersApi.listUsers).mockRejectedValue(new TypeError('Failed to fetch'))

    await button('Sperren').trigger('click')
    await flushPromises()

    // A network hiccup during the quiet reload must not blank a list that was fine a moment ago.
    expect(wrapper.text()).toContain('erika')
    expect(wrapper.text()).not.toContain('Erneut versuchen')
  })

  it('closes the erase confirmation when the erase is refused, so the toast is not hidden', async () => {
    vi.mocked(usersApi.eraseUser).mockRejectedValue(refusal(409, 'You cannot act on your own account here.'))
    await open()

    await button('Löschen').trigger('click')
    expect(wrapper.find('[data-testid="dialog"]').exists()).toBe(true)
    await wrapper.find('#confirm-phrase').setValue('LÖSCHEN')
    await button('Konto löschen').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['You cannot act on your own account here.'])
    expect(wrapper.find('[data-testid="dialog"]').exists()).toBe(false)
    expect(usersApi.listUsers).toHaveBeenCalledTimes(2)
  })

  it('keeps the create form open when the name is refused, so it can be corrected', async () => {
    vi.mocked(usersApi.createUser).mockRejectedValue(refusal(422, 'That username is taken.'))
    await open()

    await button('Neuer Benutzer').trigger('click')
    await wrapper.find('#new-user-username').setValue('erika')
    await wrapper.find('form#create-user').trigger('submit')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['That username is taken.'])
    expect(wrapper.find('#new-user-username').exists()).toBe(true)
    expect((wrapper.find('#new-user-username').element as HTMLInputElement).value).toBe('erika')
  })
})
