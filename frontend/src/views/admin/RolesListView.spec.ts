import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import * as rolesApi from '@/api/admin/roles'
import type { AdminRole } from '@/api/admin/roles'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

import { refusal, stubs } from './listRefusals.helpers'
import RolesListView from './RolesListView.vue'

/**
 * What the role list does when the server refuses a change.
 *
 * Same defect as the other lists: the refusal was a toast and nothing else, so a role that had
 * been deleted meanwhile stayed in the table, and the permissions dialog stayed open over the
 * toast. The server's `detail` stays English and is shown as it is.
 */
vi.mock('@/api/admin/roles', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/admin/roles')>()),
  listRoles: vi.fn(),
  setRolePermissions: vi.fn(),
  updateRole: vi.fn(),
  deleteRole: vi.fn(),
}))
vi.mock('@/api/admin/permissions', () => ({
  listPermissions: vi.fn().mockResolvedValue({
    items: [{ id: 'p1', name: 'audit.read', resource: 'audit', action: 'read' }],
  }),
}))

const role: AdminRole = { id: 'r1', name: 'ROLE_SUPPORT', description: null, permissions: ['audit.read'] }

describe('RolesListView refusals', () => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let wrapper: any

  const toasts = () => useToast().toasts.value
  const button = (label: string) =>
    wrapper.findAll('button').find((b: { text: () => string }) => b.text().includes(label))
  const dialogOpen = (): boolean => wrapper.find('[data-testid="dialog"]').exists()

  async function open() {
    wrapper = mount(RolesListView, { global: { stubs } })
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
      permissions: ['role.read', 'role.create', 'role.update', 'role.delete', 'permission.grant'],
      mfaEnrolled: false,
      mfaRequired: false,
    }
    vi.mocked(rolesApi.listRoles).mockResolvedValue({ items: [role], page: 1, perPage: 25, total: 1 })
  })

  afterEach(() => {
    wrapper?.unmount()
  })

  it('reloads and closes the permissions dialog when the grant is refused', async () => {
    vi.mocked(rolesApi.setRolePermissions).mockRejectedValue(refusal(409, 'A role may only carry permissions you hold yourself.'))
    await open()
    expect(rolesApi.listRoles).toHaveBeenCalledTimes(1)

    await button('Berechtigungen…').trigger('click')
    expect(dialogOpen()).toBe(true)
    await button('Berechtigungen speichern').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['A role may only carry permissions you hold yourself.'])
    expect(rolesApi.listRoles).toHaveBeenCalledTimes(2)
    expect(dialogOpen()).toBe(false)
  })

  it('shows what the reload found: a role that was refused as gone is no longer listed', async () => {
    vi.mocked(rolesApi.deleteRole).mockRejectedValue(refusal(404, 'Role not found.'))
    await open()
    expect(wrapper.text()).toContain('ROLE_SUPPORT')
    vi.mocked(rolesApi.listRoles).mockResolvedValue({ items: [], page: 1, perPage: 25, total: 0 })

    await button('Löschen…').trigger('click')
    await button('Rolle löschen').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['Role not found.'])
    expect(dialogOpen()).toBe(false)
    expect(wrapper.text()).not.toContain('ROLE_SUPPORT')
  })

  it('closes the description form when the role is gone', async () => {
    vi.mocked(rolesApi.updateRole).mockRejectedValue(refusal(404, 'Role not found.'))
    await open()

    await button('Beschreibung bearbeiten').trigger('click')
    await wrapper.find('form#edit-role').trigger('submit')
    await flushPromises()

    expect(rolesApi.listRoles).toHaveBeenCalledTimes(2)
    expect(dialogOpen()).toBe(false)
  })

  it('keeps the permissions dialog open, with the draft, when the save fails for another reason', async () => {
    vi.mocked(rolesApi.setRolePermissions).mockRejectedValue(new TypeError('Failed to fetch'))
    await open()

    await button('Berechtigungen…').trigger('click')
    const box = wrapper.find('input[type="checkbox"]')
    expect(box.element.checked).toBe(true)
    await box.setValue(false)
    await button('Berechtigungen speichern').trigger('click')
    await flushPromises()

    expect(dialogOpen()).toBe(true)
    expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(false)
  })
})
