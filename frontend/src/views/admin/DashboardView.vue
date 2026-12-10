<script setup lang="ts">
import { ChevronRight, ScrollText, ShieldCheck, Users, UsersRound, type LucideIcon } from 'lucide-vue-next'
import { computed, onMounted } from 'vue'

import { humaniseEventType, type AdminSecurityEvent } from '@/api/admin/auditEvents'
import InfoTip from '@/components/InfoTip.vue'
import PageHeader from '@/components/app/PageHeader.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { useDashboardOverview } from '@/composables/useDashboardOverview'
import { useNavigation } from '@/composables/useNavigation'
import { usePermission } from '@/composables/usePermission'
import { navigation } from '@/navigation'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const sections = useNavigation()
const { overview, loading, load } = useDashboardOverview()

const canReadAudit = usePermission('audit.read')
const canCreateUser = usePermission('user.create')

onMounted(() => void load())

const now = new Date()
const today = now.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
const greeting = now.getHours() < 11 ? 'Guten Morgen' : now.getHours() < 18 ? 'Guten Tag' : 'Guten Abend'

const permissionCount = computed(() => auth.user?.permissions.length ?? 0)

/** Everything reachable from here except the dashboard itself. */
const reachable = computed(() =>
  sections.value.flatMap((section) => section.items).filter((item) => item.to !== '/admin'),
)

/** Everything the admin area offers, minus what this caller may reach. */
const unavailable = computed(() => {
  const visible = new Set(sections.value.flatMap((section) => section.items.map((i) => i.to)))

  return navigation.flatMap((section) => section.items).filter((item) => !visible.has(item.to))
})

interface Figure {
  label: string
  to: string
  icon: LucideIcon
  value: number | null
  note: string
  alert?: boolean
}

const figures = computed<Figure[]>(() => {
  const o = overview.value
  const all: (Figure & { permission: string })[] = [
    {
      label: 'Benutzer',
      to: '/admin/users',
      icon: Users,
      permission: 'user.read',
      value: o.users,
      note: o.suspendedUsers ? `${o.suspendedUsers} gesperrt` : 'Keines gesperrt',
      alert: (o.suspendedUsers ?? 0) > 0,
    },
    {
      label: 'Gruppen',
      to: '/admin/groups',
      icon: UsersRound,
      permission: 'group.read',
      value: o.groups,
      note: 'Rollen für ganze Teams',
    },
    {
      label: 'Rollen',
      to: '/admin/roles',
      icon: ShieldCheck,
      permission: 'role.read',
      value: o.roles,
      note: 'Bündel von Berechtigungen',
    },
    {
      label: 'Audit-Ereignisse',
      to: '/admin/audit',
      icon: ScrollText,
      permission: 'audit.read',
      value: o.auditEvents,
      note: 'Insgesamt protokolliert',
    },
  ]

  return all.filter((figure) => auth.can(figure.permission))
})

const initials = (event: AdminSecurityEvent): string =>
  (event.actorUsername ?? 'System').slice(0, 2).toUpperCase()

const timeOf = (iso: string): string => {
  const date = new Date(iso)
  return date.toDateString() === new Date().toDateString()
    ? date.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
    : date.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' })
}
</script>

<template>
  <div class="space-y-8">
    <PageHeader :eyebrow="today" :title="`${greeting}, ${auth.user?.username ?? ''}`">
      <template #info>
        Sie haben {{ permissionCount }} Berechtigungen. Der Server prüft sie bei jeder Anfrage neu.
        Bekommen Sie eine weitere, gilt sie sofort, ohne dass Sie sich neu anmelden müssen.
      </template>
      <template #actions>
        <Button v-if="canReadAudit" as-child variant="outline">
          <RouterLink to="/admin/audit">Audit-Protokoll</RouterLink>
        </Button>
        <Button v-if="canCreateUser" as-child>
          <RouterLink to="/admin/users">Benutzer verwalten</RouterLink>
        </Button>
      </template>
    </PageHeader>

    <section v-if="figures.length > 0" aria-label="Kennzahlen" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <RouterLink
        v-for="figure in figures"
        :key="figure.to"
        :to="figure.to"
        class="group flex flex-col gap-3.5 rounded-2xl border border-border bg-card p-5 shadow-card transition-colors hover:bg-accent/60"
      >
        <span class="flex items-center justify-between text-sm font-medium text-muted-foreground">
          {{ figure.label }}
          <span class="grid size-8 place-items-center rounded-lg bg-primary/12 text-primary">
            <component :is="figure.icon" class="size-4" />
          </span>
        </span>
        <Skeleton v-if="loading" class="h-8 w-16" />
        <span v-else class="text-3xl font-semibold leading-none tracking-tight tabular-nums">
          {{ figure.value ?? 'nicht verfügbar' }}
        </span>
        <span :class="['text-sm', figure.alert ? 'font-medium text-destructive' : 'text-muted-foreground']">
          {{ figure.note }}
        </span>
      </RouterLink>
    </section>

    <div class="flex flex-wrap items-start gap-5">
      <Card v-if="canReadAudit" class="min-w-0 flex-[2_1_32rem]">
        <div class="flex items-center justify-between border-b border-border px-5 py-4">
          <h2 class="text-base font-semibold">Letzte Aktivität</h2>
          <RouterLink to="/admin/audit" class="text-sm font-medium text-primary hover:underline">
            Alles ansehen
          </RouterLink>
        </div>
        <ul class="p-2">
          <template v-if="loading">
            <li v-for="n in 5" :key="n" class="flex items-center gap-3.5 p-3">
              <Skeleton class="size-9 rounded-full" />
              <Skeleton class="h-4 flex-1" />
            </li>
          </template>
          <li
            v-for="event in overview.recentEvents"
            v-else
            :key="event.id"
            class="flex items-center gap-3.5 rounded-xl p-3 transition-colors hover:bg-muted/60"
          >
            <span
              :class="[
                'grid size-9 shrink-0 place-items-center rounded-full text-xs font-semibold',
                event.highSeverity ? 'bg-destructive/12 text-destructive' : 'bg-primary/12 text-primary',
              ]"
              aria-hidden="true"
            >
              {{ initials(event) }}
            </span>
            <span class="flex min-w-0 flex-1 flex-col">
              <span class="truncate font-medium">{{ humaniseEventType(event.type) }}</span>
              <span class="truncate text-sm text-muted-foreground">
                {{ event.actorUsername ?? 'System' }}<template v-if="event.ipAddress"> · {{ event.ipAddress }}</template>
              </span>
            </span>
            <Badge v-if="event.highSeverity" variant="destructive">Kritisch</Badge>
            <span class="w-12 text-right text-sm tabular-nums text-muted-foreground">{{ timeOf(event.occurredAt) }}</span>
          </li>
          <li
            v-if="!loading && overview.recentEvents.length === 0"
            class="px-3 py-8 text-center text-sm text-muted-foreground"
          >
            Noch keine Ereignisse.
          </li>
        </ul>
      </Card>

      <div class="flex min-w-0 flex-[1_1_20rem] flex-col gap-5">
        <Card v-if="reachable.length > 0" class="p-2">
          <h2 class="px-3 pb-1 pt-3 text-base font-semibold">Schnellzugriff</h2>
          <RouterLink
            v-for="item in reachable"
            :key="item.to"
            :to="item.to"
            class="flex items-center gap-3 rounded-xl px-3 py-2.5 transition-colors hover:bg-muted/60"
          >
            <component :is="item.icon" class="size-4 text-muted-foreground" />
            <span class="flex-1 font-medium">{{ item.label }}</span>
            <code class="font-mono text-xs text-muted-foreground">{{ item.permission }}</code>
            <ChevronRight class="size-4 text-muted-foreground" />
          </RouterLink>
        </Card>

        <Card class="space-y-3.5 p-5">
          <h2 class="text-base font-semibold">Ihre Sicherheit</h2>
          <div class="flex items-center gap-2.5">
            <span :class="['size-2 rounded-full', auth.user?.mfaEnrolled ? 'bg-success' : 'bg-warning']" />
            <span class="flex-1">Zwei-Faktor-Anmeldung</span>
            <Badge :variant="auth.user?.mfaEnrolled ? 'success' : 'warning'">
              {{ auth.user?.mfaEnrolled ? 'Aktiv' : 'Aus' }}
            </Badge>
          </div>
          <div class="flex items-center gap-2.5">
            <span class="size-2 rounded-full bg-primary" />
            <span class="flex-1">Aktive Sitzungen</span>
            <span class="font-semibold tabular-nums">{{ overview.sessions ?? 'unbekannt' }}</span>
          </div>
          <Button as-child variant="outline" class="w-full">
            <RouterLink to="/account">Konto verwalten</RouterLink>
          </Button>
        </Card>

        <!--
          Deliberately shown rather than hidden. Permissions are resolved server-side and take
          effect on the next request (ADR-0011), so an administrator can grant one of these and
          this list shrinks on reload, without a sign-out. Naming what is missing is also how
          someone works out what to ask for.
        -->
        <Card v-if="unavailable.length > 0" class="space-y-3 p-5">
          <div class="flex items-center gap-1.5">
            <h2 class="text-base font-semibold">Für Sie gesperrt</h2>
            <InfoTip>
              Diese Bereiche gibt es, Ihrem Konto fehlt aber die nötige Berechtigung. Sobald Ihre
              Administration sie erteilt, sind sie da. Neu anmelden müssen Sie sich dafür nicht.
            </InfoTip>
          </div>
          <ul class="space-y-2 text-sm">
            <li v-for="item in unavailable" :key="item.to" class="flex items-center gap-2.5">
              <component :is="item.icon" class="size-4 text-muted-foreground" />
              <span class="flex-1">{{ item.label }}</span>
              <code class="font-mono text-xs text-muted-foreground">{{ item.permission }}</code>
            </li>
          </ul>
        </Card>
      </div>
    </div>
  </div>
</template>
