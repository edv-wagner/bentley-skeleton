import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

import * as usersApi from '@/api/admin/users'
import type { AdminUserDetail } from '@/api/admin/users'
import { ApiError, type Problem } from '@/api/problem'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

import UserDetailView from './UserDetailView.vue'

/**
 * What an administrator sees when the server answers a single-account action with a refusal.
 *
 * Since the privilege ceiling, those endpoints answer 403 (the account holds more than the actor),
 * 404 (it is not visible to the actor, or it is gone) and 409 (it is the actor's own account, or the
 * last super administrator), all as problem+json. The server's `detail` is English and is shown as
 * it is (a German UI showing English server text is a separate topic). What the view owns is what
 * happens next: a refused checkbox must not stay ticked, a vanished account must not keep its
 * controls, and a refused dialog must not stay open over a toast it hides.
 */
vi.mock('@/api/admin/users', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/admin/users')>()),
  describeUser: vi.fn(),
  revokeRole: vi.fn(),
  assignRole: vi.fn(),
  resetUserPassword: vi.fn(),
}))
vi.mock('@/api/admin/roles', () => ({
  listRoles: vi.fn().mockResolvedValue({
    items: [{ id: 'r1', name: 'ROLE_EDITOR', description: null, permissions: [] }],
  }),
}))
vi.mock('@/api/auth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/auth')>()),
  adminResetMfa: vi.fn(),
  adminSetMfaRequired: vi.fn(),
}))

const USER_ID = '0190aaaa-0000-7000-8000-000000000001'

// The ui/dialog barrel exports reka-ui's DialogRoot as `Dialog`, so that is the name to stub.
const DialogStub = defineComponent({
  name: 'DialogRoot',
  props: { open: { type: Boolean, default: false } },
  template: '<div v-if="open" data-testid="dialog"><slot /></div>',
})
const slotStub = (name: string) => defineComponent({ name, template: '<div><slot /></div>' })
const stubs = {
  DialogRoot: DialogStub,
  DialogContent: slotStub('DialogContent'),
  DialogHeader: slotStub('DialogHeader'),
  DialogTitle: slotStub('DialogTitle'),
  DialogDescription: slotStub('DialogDescription'),
  DialogFooter: slotStub('DialogFooter'),
}

function detail(): AdminUserDetail {
  return {
    id: USER_ID,
    username: 'erika',
    status: 'active',
    createdAt: '2026-01-01T00:00:00+00:00',
    aclVersion: 1,
    security: {
      failedLoginCount: 0,
      lockedUntil: null,
      passwordChangedAt: '2026-01-01T00:00:00+00:00',
      mfaEnrolled: false,
      mfaRequired: false,
    },
    access: { roles: ['ROLE_EDITOR'], groups: [], effectivePermissions: [] },
  }
}

function refusal(status: number, detailText: string): ApiError {
  const problem: Problem = {
    type: 'about:blank',
    title: 'Refused',
    status,
    detail: detailText,
    requestId: 'req-1',
  }
  return new ApiError(problem, new Response(null, { status }))
}

function makeRouter() {
  const page = { template: '<div />' }
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/users', name: 'admin-users', component: page },
      { path: '/admin/users/:id', name: 'admin-user', component: page },
      { path: '/admin/forbidden', name: 'admin-forbidden', component: page },
    ],
  })
}

describe('UserDetailView refusals', () => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let wrapper: any
  let router: ReturnType<typeof makeRouter>

  async function open() {
    router = makeRouter()
    await router.push(`/admin/users/${USER_ID}`)
    wrapper = mount(UserDetailView, { global: { plugins: [router], stubs } })
    await flushPromises()
  }

  const toasts = () => useToast().toasts.value

  beforeEach(() => {
    vi.clearAllMocks()
    useToast().toasts.value = []
    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.user = {
      id: 'admin-id',
      username: 'admin',
      roles: [],
      permissions: ['user.read', 'user.update', 'user.delete', 'permission.grant', 'permission.revoke'],
      mfaEnrolled: false,
      mfaRequired: false,
    }
    vi.mocked(usersApi.describeUser).mockResolvedValue(detail())
  })

  afterEach(() => {
    wrapper?.unmount()
  })

  it('says the account is gone, and offers the way back, when it cannot be loaded', async () => {
    vi.mocked(usersApi.describeUser).mockRejectedValue(refusal(404, 'User not found.'))

    await open()

    expect(wrapper.text()).toContain('Diesen Benutzer gibt es nicht mehr.')
    expect(wrapper.text()).not.toContain('Erneut versuchen')
    expect(toasts()).toHaveLength(0)
    const back = wrapper.findAll('button').filter((b: { text: () => string }) => b.text().includes('Zurück zu den Benutzern'))
    expect(back).toHaveLength(1)

    await back[0].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('admin-users')
  })

  it('sends the administrator to the no-access page when the whole account is refused', async () => {
    vi.mocked(usersApi.describeUser).mockRejectedValue(refusal(403, 'You do not have permission to perform this action.'))

    await open()

    expect(router.currentRoute.value.name).toBe('admin-forbidden')
  })

  it('shows the 409 text, reloads, and puts the role checkbox back', async () => {
    vi.mocked(usersApi.revokeRole).mockRejectedValue(
      refusal(409, 'This would leave the installation without an active super administrator.'),
    )
    await open()
    expect(vi.mocked(usersApi.describeUser)).toHaveBeenCalledTimes(1)

    const checkbox = wrapper.find('input[type="checkbox"]')
    expect(checkbox.element.checked).toBe(true)
    await checkbox.setValue(false)
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual([
      'This would leave the installation without an active super administrator.',
    ])
    expect(toasts()[0]?.description).toBe('Referenz: req-1')
    expect(vi.mocked(usersApi.describeUser)).toHaveBeenCalledTimes(2)
    // The role is still held, so the box must say so. The binding alone cannot restore it: the
    // value it renders did not change, so Vue sees nothing to patch.
    expect(checkbox.element.checked).toBe(true)
  })

  it('closes the reset dialog and shows the message when the reset is refused with 409', async () => {
    vi.mocked(usersApi.resetUserPassword).mockRejectedValue(refusal(409, 'You cannot act on your own account here.'))
    await open()

    await wrapper.findAll('button').find((b: { text: () => string }) => b.text().includes('Passwort zurücksetzen')).trigger('click')
    expect(wrapper.find('[data-testid="dialog"]').exists()).toBe(true)

    const confirm = wrapper.findAll('[data-testid="dialog"] button').find((b: { text: () => string }) => b.text() === 'Passwort zurücksetzen')
    await confirm.trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['You cannot act on your own account here.'])
    expect(wrapper.find('[data-testid="dialog"]').exists()).toBe(false)
  })

  it('shows that the account is gone when an action finds it deleted', async () => {
    vi.mocked(usersApi.revokeRole).mockRejectedValue(refusal(404, 'User not found.'))
    await open()
    vi.mocked(usersApi.describeUser).mockRejectedValue(refusal(404, 'User not found.'))

    await wrapper.find('input[type="checkbox"]').setValue(false)
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['User not found.'])
    expect(wrapper.text()).toContain('Diesen Benutzer gibt es nicht mehr.')
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
  })
})
