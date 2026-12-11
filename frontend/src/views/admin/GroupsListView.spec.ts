import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import * as groupsApi from '@/api/admin/groups'
import type { AdminGroup } from '@/api/admin/groups'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

import GroupsListView from './GroupsListView.vue'
import { refusal, stubs } from './listRefusals.helpers'

/**
 * What the group list does when the server refuses a change.
 *
 * The toast was all there was: the list kept showing the group as it had been, and a roles or
 * members dialog stayed open over the toast that explained why the save was refused. The server's
 * `detail` stays English and is shown as it is.
 */
vi.mock('@/api/admin/groups', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/admin/groups')>()),
  listGroups: vi.fn(),
  listGroupMembers: vi.fn(),
  setGroupRoles: vi.fn(),
  setGroupMembers: vi.fn(),
  updateGroup: vi.fn(),
  deleteGroup: vi.fn(),
}))
vi.mock('@/api/admin/roles', () => ({
  listRoles: vi.fn().mockResolvedValue({
    items: [{ id: 'r1', name: 'ROLE_EDITOR', description: null, permissions: [] }],
  }),
}))
vi.mock('@/api/admin/users', () => ({
  listUsers: vi.fn().mockResolvedValue({ items: [], page: 1, perPage: 50, total: 0 }),
}))

const group: AdminGroup = { id: 'g1', name: 'platform', description: null, roles: ['ROLE_EDITOR'], memberCount: 2 }

describe('GroupsListView refusals', () => {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  let wrapper: any

  const toasts = () => useToast().toasts.value
  const button = (label: string) =>
    wrapper.findAll('button').find((b: { text: () => string }) => b.text().includes(label))
  const dialogOpen = (): boolean => wrapper.find('[data-testid="dialog"]').exists()

  async function open() {
    wrapper = mount(GroupsListView, { global: { stubs } })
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
      permissions: ['group.read', 'group.create', 'group.update', 'group.delete'],
      mfaEnrolled: false,
      mfaRequired: false,
    }
    vi.mocked(groupsApi.listGroups).mockResolvedValue({ items: [group], page: 1, perPage: 25, total: 1 })
    vi.mocked(groupsApi.listGroupMembers).mockResolvedValue({ items: [], page: 1, perPage: 25, total: 0 })
  })

  afterEach(() => {
    wrapper?.unmount()
  })

  it('reloads and closes the roles dialog when the roles are refused', async () => {
    vi.mocked(groupsApi.setGroupRoles).mockRejectedValue(refusal(409, 'You can only attach roles whose rights you hold yourself.'))
    await open()
    expect(groupsApi.listGroups).toHaveBeenCalledTimes(1)

    await button('Rollen…').trigger('click')
    expect(dialogOpen()).toBe(true)
    await button('Rollen speichern').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['You can only attach roles whose rights you hold yourself.'])
    expect(groupsApi.listGroups).toHaveBeenCalledTimes(2)
    expect(dialogOpen()).toBe(false)
  })

  it('reloads and closes the members dialog when the group is gone', async () => {
    vi.mocked(groupsApi.setGroupMembers).mockRejectedValue(refusal(404, 'Group not found.'))
    await open()

    await button('Mitglieder…').trigger('click')
    await flushPromises()
    expect(dialogOpen()).toBe(true)
    await button('Mitglieder speichern').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['Group not found.'])
    expect(groupsApi.listGroups).toHaveBeenCalledTimes(2)
    expect(dialogOpen()).toBe(false)
  })

  it('shows what the reload found: a group that was refused as gone is no longer listed', async () => {
    vi.mocked(groupsApi.deleteGroup).mockRejectedValue(refusal(404, 'Group not found.'))
    await open()
    expect(wrapper.text()).toContain('platform')
    vi.mocked(groupsApi.listGroups).mockResolvedValue({ items: [], page: 1, perPage: 25, total: 0 })

    await button('Löschen…').trigger('click')
    await button('Gruppe löschen').trigger('click')
    await flushPromises()

    expect(toasts().map((t) => t.title)).toEqual(['Group not found.'])
    expect(dialogOpen()).toBe(false)
    expect(wrapper.text()).not.toContain('platform')
  })

  it('closes the edit form when the group is gone, but keeps it when only the name is refused', async () => {
    await open()

    vi.mocked(groupsApi.updateGroup).mockRejectedValue(refusal(422, 'That name is taken.'))
    await button('Details bearbeiten').trigger('click')
    await wrapper.find('form#edit-group').trigger('submit')
    await flushPromises()
    expect(dialogOpen()).toBe(true)

    vi.mocked(groupsApi.updateGroup).mockRejectedValue(refusal(404, 'Group not found.'))
    await wrapper.find('form#edit-group').trigger('submit')
    await flushPromises()
    expect(dialogOpen()).toBe(false)
  })

  it('keeps the roles dialog open, with the draft, when the save fails for another reason', async () => {
    vi.mocked(groupsApi.setGroupRoles).mockRejectedValue(new TypeError('Failed to fetch'))
    await open()

    await button('Rollen…').trigger('click')
    const box = wrapper.find('input[type="checkbox"]')
    expect(box.element.checked).toBe(true)
    await box.setValue(false)
    await button('Rollen speichern').trigger('click')
    await flushPromises()

    expect(dialogOpen()).toBe(true)
    expect(wrapper.find('input[type="checkbox"]').element.checked).toBe(false)
  })
})
