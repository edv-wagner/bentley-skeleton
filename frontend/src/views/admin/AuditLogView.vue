<script setup lang="ts">
import { ChevronRight, LockKeyhole, Search } from 'lucide-vue-next'
import { computed, onMounted, ref } from 'vue'

import {
  AUDIT_EVENT_TYPES,
  humaniseEventType,
  listAuditEvents,
  type AdminSecurityEvent,
} from '@/api/admin/auditEvents'
import PageHeader from '@/components/app/PageHeader.vue'
import DataTablePagination from '@/components/data/DataTablePagination.vue'
import EmptyState from '@/components/data/EmptyState.vue'
import ErrorState from '@/components/data/ErrorState.vue'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { usePaginatedResource } from '@/composables/usePaginatedResource'
import { cn } from '@/lib/utils'

const filters = ref<Record<string, string | undefined>>({ q: '', type: undefined })

const { items, page, perPage, total, loading, error, load } =
  usePaginatedResource<AdminSecurityEvent>(
    ({ page, perPage }) =>
      listAuditEvents({
        page,
        perPage,
        q: filters.value.q || undefined,
        type: filters.value.type || undefined,
      }),
    filters,
  )

onMounted(() => void load())

/** The one row whose details are open. One at a time keeps the timeline readable. */
const expanded = ref<string | null>(null)

const dayLabel = (iso: string): string => {
  const date = new Date(iso)
  const today = new Date()
  const yesterday = new Date(today)
  yesterday.setDate(today.getDate() - 1)

  if (date.toDateString() === today.toDateString()) return 'Heute'
  if (date.toDateString() === yesterday.toDateString()) return 'Gestern'

  return date.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })
}

/**
 * The page the server returned, split into runs of the same day.
 *
 * Only presentation: the order is the server's, and nothing is filtered or counted here.
 */
const days = computed(() => {
  const runs: { day: string; events: AdminSecurityEvent[] }[] = []

  for (const event of items.value) {
    const day = dayLabel(event.occurredAt)
    const last = runs.at(-1)
    if (last && last.day === day) {
      last.events.push(event)
    } else {
      runs.push({ day, events: [event] })
    }
  }

  return runs
})

const time = (iso: string): string =>
  new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })

const fullDate = (iso: string): string => new Date(iso).toLocaleString('de-DE')
</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Audit-Protokoll">
      Jede sicherheitsrelevante Aktion, in der Reihenfolge, in der sie passiert ist.
    </PageHeader>

    <p class="flex items-center gap-2.5 rounded-xl bg-primary/10 px-4 py-3 text-sm text-primary">
      <LockKeyhole class="size-4 shrink-0" />
      Einträge lassen sich weder ändern noch löschen. Das sichert die Datenbank selbst ab, nicht
      nur die Anwendung.
    </p>

    <div class="flex flex-wrap items-center gap-3">
      <div class="relative min-w-56 flex-1 sm:max-w-sm">
        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
        <Input
          v-model="filters.q"
          class="pl-9"
          placeholder="Ereignis, IP, Anfrage oder Auslöser-ID"
          aria-label="Audit-Protokoll durchsuchen"
        />
      </div>
      <select
        v-model="filters.type"
        aria-label="Nach Ereignis filtern"
        class="h-10 cursor-pointer rounded-lg border border-input bg-card px-3 text-sm shadow-xs"
      >
        <option :value="undefined">Alle Ereignisse</option>
        <option v-for="type in AUDIT_EVENT_TYPES" :key="type.value" :value="type.value">
          {{ type.label }}
        </option>
      </select>
    </div>

    <div v-if="error" class="rounded-2xl border border-border bg-card shadow-card">
      <ErrorState :error="error" @retry="load()" />
    </div>

    <div v-else-if="loading && items.length === 0" class="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-card">
      <Skeleton v-for="n in 6" :key="n" class="h-11 w-full" />
    </div>

    <div v-else-if="items.length === 0" class="rounded-2xl border border-dashed border-border bg-card">
      <EmptyState
        title="Keine passenden Ereignisse"
        description="Gesucht wird in Ereignistyp, IP, Anfrage und Auslöser-ID. Auch ein Teil reicht."
      />
    </div>

    <section v-for="run in days" v-else :key="run.day" class="space-y-2">
      <h2 class="text-[0.6875rem] font-medium uppercase tracking-wider text-muted-foreground">{{ run.day }}</h2>
      <ul class="rounded-2xl border border-border bg-card p-1.5 shadow-card">
        <li v-for="event in run.events" :key="event.id">
          <button
            type="button"
            :aria-expanded="expanded === event.id"
            class="flex w-full cursor-pointer flex-wrap items-center gap-x-4 gap-y-1 rounded-xl px-3.5 py-3 text-left transition-colors hover:bg-muted/60"
            @click="expanded = expanded === event.id ? null : event.id"
          >
            <time :datetime="event.occurredAt" class="w-12 font-mono text-[0.8125rem] text-muted-foreground">
              {{ time(event.occurredAt) }}
            </time>
            <span
              :class="
                cn(
                  'size-2.5 shrink-0 rounded-full ring-4',
                  event.highSeverity ? 'bg-destructive ring-destructive/15' : 'bg-primary ring-primary/15',
                )
              "
              aria-hidden="true"
            />
            <span class="min-w-40 flex-1 font-medium">{{ humaniseEventType(event.type) }}</span>
            <Badge v-if="event.highSeverity" variant="destructive">Kritisch</Badge>
            <span class="w-32 truncate text-sm text-muted-foreground">
              <template v-if="event.actorUsername">{{ event.actorUsername }}</template>
              <template v-else-if="event.actorId">Gelöschtes Konto</template>
              <template v-else>System</template>
            </span>
            <code class="hidden w-32 truncate font-mono text-xs text-muted-foreground sm:block">
              {{ event.ipAddress ?? 'keine IP' }}
            </code>
            <ChevronRight
              :class="cn('size-4 text-muted-foreground transition-transform', expanded === event.id && 'rotate-90')"
            />
          </button>

          <dl
            v-if="expanded === event.id"
            class="mb-2 ml-3.5 mr-3.5 grid grid-cols-[max-content_1fr] gap-x-5 gap-y-1.5 rounded-xl border border-border bg-background px-4 py-3.5 text-sm sm:ml-20"
          >
            <dt class="text-muted-foreground">Ereignistyp</dt>
            <dd><code class="font-mono text-xs">{{ event.type }}</code></dd>
            <dt class="text-muted-foreground">Auslöser-ID</dt>
            <dd><code class="break-all font-mono text-xs">{{ event.actorId ?? 'System' }}</code></dd>
            <dt class="text-muted-foreground">IP-Adresse</dt>
            <dd><code class="font-mono text-xs">{{ event.ipAddress ?? 'keine' }}</code></dd>
            <dt class="text-muted-foreground">Anfrage</dt>
            <dd><code class="break-all font-mono text-xs">{{ event.requestId ?? 'keine' }}</code></dd>
            <dt class="text-muted-foreground">Zeitpunkt</dt>
            <dd>{{ fullDate(event.occurredAt) }}</dd>
          </dl>
        </li>
      </ul>
    </section>

    <DataTablePagination v-model:page="page" :per-page="perPage" :total="total" :loading="loading" />
  </div>
</template>
