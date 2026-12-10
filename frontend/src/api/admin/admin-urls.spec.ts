import { beforeEach, describe, expect, it, vi } from 'vitest'

import { adminResetMfa, adminSetMfaRequired } from '@/api/auth'
import { api } from '@/api/client'

import { deleteGroup, listGroupMembers, setGroupMembers, setGroupRoles, updateGroup } from './groups'
import { deleteRole, setRolePermissions, updateRole } from './roles'
import {
  assignRole,
  changeUserStatus,
  describeUser,
  eraseUser,
  resetUserPassword,
  revokeRole,
  revokeUserSessions,
  updateUser,
} from './users'

/**
 * Every id and name that reaches a URL is one path segment, whatever it contains (F-52bb01c083).
 *
 * The admin screens take the user id from the address bar. An id such as `<uuid>?` used to be
 * pasted into `/users/${id}/roles/${role}` unencoded, so the `?` ended the path and the rest
 * became a query string: the request an administrator sent for "revoke this role" arrived at the
 * server as `DELETE /users/<uuid>`, the erasure endpoint. Encoding each segment keeps `?`, `#`
 * and `/` inside it, where they are just characters of an id that will not be found.
 */
vi.mock('@/api/client', () => ({
  api: {
    get: vi.fn().mockResolvedValue({}),
    post: vi.fn().mockResolvedValue({}),
    put: vi.fn().mockResolvedValue({}),
    patch: vi.fn().mockResolvedValue({}),
    delete: vi.fn().mockResolvedValue({}),
  },
}))

const HOSTILE = 'abc?x=1#/../roles'
const ENCODED = encodeURIComponent(HOSTILE)

function urlOf(method: 'get' | 'post' | 'put' | 'patch' | 'delete'): string {
  const calls = vi.mocked(api[method]).mock.calls
  return String(calls[calls.length - 1]?.[0])
}

describe('admin API URLs', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('encodes the user id in every user call', async () => {
    await describeUser(HOSTILE)
    expect(urlOf('get')).toBe(`/api/v1/admin/users/${ENCODED}`)

    await updateUser(HOSTILE, 'name')
    expect(urlOf('patch')).toBe(`/api/v1/admin/users/${ENCODED}`)

    await revokeUserSessions(HOSTILE)
    expect(urlOf('post')).toBe(`/api/v1/admin/users/${ENCODED}/sessions/revoke`)

    await resetUserPassword(HOSTILE)
    expect(urlOf('post')).toBe(`/api/v1/admin/users/${ENCODED}/password`)

    await changeUserStatus(HOSTILE, 'suspended')
    expect(urlOf('patch')).toBe(`/api/v1/admin/users/${ENCODED}/status`)

    await eraseUser(HOSTILE)
    expect(urlOf('delete')).toBe(`/api/v1/admin/users/${ENCODED}`)

    await assignRole(HOSTILE, 'ROLE_X')
    expect(urlOf('post')).toBe(`/api/v1/admin/users/${ENCODED}/roles`)
  })

  it('keeps a revoke-role request a revoke-role request, whatever the id says', async () => {
    await revokeRole('0190aaaa-0000-7000-8000-000000000001?', 'ROLE_X')

    // The defect: this arrived as DELETE /api/v1/admin/users/<uuid> with a query string.
    expect(urlOf('delete')).toBe('/api/v1/admin/users/0190aaaa-0000-7000-8000-000000000001%3F/roles/ROLE_X')
  })

  it('encodes the role name as a segment of its own', async () => {
    await revokeRole('0190aaaa-0000-7000-8000-000000000001', HOSTILE)

    expect(urlOf('delete')).toBe(`/api/v1/admin/users/0190aaaa-0000-7000-8000-000000000001/roles/${ENCODED}`)
  })

  it('encodes the id in every group call', async () => {
    await updateGroup(HOSTILE, 'n', null)
    expect(urlOf('patch')).toBe(`/api/v1/admin/groups/${ENCODED}`)

    await setGroupRoles(HOSTILE, [])
    expect(urlOf('put')).toBe(`/api/v1/admin/groups/${ENCODED}/roles`)

    await setGroupMembers(HOSTILE, [])
    expect(urlOf('put')).toBe(`/api/v1/admin/groups/${ENCODED}/members`)

    await listGroupMembers(HOSTILE)
    expect(urlOf('get')).toBe(`/api/v1/admin/groups/${ENCODED}/members`)

    await deleteGroup(HOSTILE)
    expect(urlOf('delete')).toBe(`/api/v1/admin/groups/${ENCODED}`)
  })

  it('encodes the id in every role call', async () => {
    await updateRole(HOSTILE, null)
    expect(urlOf('patch')).toBe(`/api/v1/admin/roles/${ENCODED}`)

    await setRolePermissions(HOSTILE, [])
    expect(urlOf('put')).toBe(`/api/v1/admin/roles/${ENCODED}/permissions`)

    await deleteRole(HOSTILE)
    expect(urlOf('delete')).toBe(`/api/v1/admin/roles/${ENCODED}`)
  })

  it('encodes the id in the two-factor admin calls', async () => {
    await adminSetMfaRequired(HOSTILE, true)
    expect(urlOf('put')).toBe(`/api/v1/admin/users/${ENCODED}/mfa/required`)

    await adminResetMfa(HOSTILE)
    expect(urlOf('post')).toBe(`/api/v1/admin/users/${ENCODED}/mfa/reset`)
  })
})
