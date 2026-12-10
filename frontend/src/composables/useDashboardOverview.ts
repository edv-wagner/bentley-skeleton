import { ref, shallowRef } from 'vue'

import { listAuditEvents, type AdminSecurityEvent } from '@/api/admin/auditEvents'
import { listGroups } from '@/api/admin/groups'
import { listRoles } from '@/api/admin/roles'
import { listUsers } from '@/api/admin/users'
import { listSessions } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'

/**
 * The figures on the admin dashboard.
 *
 * Every number is a list endpoint's `total`, asked for with a page size of one: the server counts,
 * the browser never does (docs/cookbook/add-frontend-view.md). A figure the caller may not read is
 * simply not requested, so the dashboard never provokes a 403. A request that fails leaves its
 * figure at null, and the card says so instead of breaking the page.
 */
export interface DashboardOverview {
  users: number | null
  suspendedUsers: number | null
  groups: number | null
  roles: number | null
  auditEvents: number | null
  recentEvents: AdminSecurityEvent[]
  sessions: number | null
}

const EMPTY: DashboardOverview = {
  users: null,
  suspendedUsers: null,
  groups: null,
  roles: null,
  auditEvents: null,
  recentEvents: [],
  sessions: null,
}

const settled = <T>(result: PromiseSettledResult<T> | undefined): T | null =>
  result?.status === 'fulfilled' ? result.value : null

export function useDashboardOverview() {
  const auth = useAuthStore()
  const overview = shallowRef<DashboardOverview>({ ...EMPTY })
  const loading = ref(false)

  async function load(): Promise<void> {
    loading.value = true

    const skip = Promise.reject(new Error('not permitted'))
    // Swallow the placeholder's rejection; allSettled reports it, nobody else should.
    skip.catch(() => undefined)

    const [users, suspended, groups, roles, audit, sessions] = await Promise.allSettled([
      auth.can('user.read') ? listUsers({ perPage: 1 }) : skip,
      auth.can('user.read') ? listUsers({ perPage: 1, status: 'suspended' }) : skip,
      auth.can('group.read') ? listGroups() : skip,
      auth.can('role.read') ? listRoles() : skip,
      auth.can('audit.read') ? listAuditEvents({ perPage: 6 }) : skip,
      listSessions(),
    ])

    const auditPage = settled(audit)

    overview.value = {
      users: settled(users)?.total ?? null,
      suspendedUsers: settled(suspended)?.total ?? null,
      groups: settled(groups)?.total ?? null,
      roles: settled(roles)?.total ?? null,
      auditEvents: auditPage?.total ?? null,
      recentEvents: auditPage?.items ?? [],
      sessions: settled(sessions)?.sessions.length ?? null,
    }

    loading.value = false
  }

  return { overview, loading, load }
}
