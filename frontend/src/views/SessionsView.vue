<script setup lang="ts">
import { ArrowLeft, Monitor, Smartphone } from 'lucide-vue-next'
import { onMounted, ref } from 'vue'

import { listSessions, type Session } from '@/api/auth'
import { ApiError } from '@/api/problem'
import PageHeader from '@/components/app/PageHeader.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'

const sessions = ref<Session[]>([])
const loading = ref(true)
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    sessions.value = (await listSessions()).sessions
  } catch (caught) {
    error.value =
      caught instanceof ApiError ? caught.message : 'Ihre Sitzungen ließen sich nicht laden.'
  } finally {
    loading.value = false
  }
})

function when(iso: string): string {
  return new Date(iso).toLocaleString('de-DE')
}

/** A readable device name. The user agent is untrusted text, so it is displayed, never parsed for meaning. */
function device(userAgent: string | null): string {
  if (!userAgent) return 'Unbekanntes Gerät'
  const match = /(Firefox|Chrome|Safari|Edge)\/[\d.]+/.exec(userAgent)
  return match ? match[1] : 'Unbekannter Browser'
}

/** Only for the icon. A wrong guess shows a laptop instead of a phone, nothing more. */
const isMobile = (userAgent: string | null): boolean => /Mobile|Android|iPhone/.test(userAgent ?? '')
</script>

<template>
  <div class="mx-auto max-w-3xl space-y-6">
    <Button as-child variant="ghost" size="sm" class="-ml-3 text-muted-foreground">
      <RouterLink :to="{ name: 'account' }"><ArrowLeft /> Zurück zu Ihrem Konto</RouterLink>
    </Button>

    <PageHeader title="Aktive Sitzungen">
      <template #info>
        Jede Zeile ist eine Anmeldung. Erkennen Sie eine nicht wieder, melden Sie sich überall ab
        und ändern Sie Ihr Passwort.
      </template>
    </PageHeader>

    <div v-if="loading" class="space-y-2 rounded-2xl border border-border bg-card p-3 shadow-card" role="status">
      <span class="sr-only">Wird geladen…</span>
      <Skeleton v-for="n in 3" :key="n" class="h-14 w-full" />
    </div>

    <p
      v-else-if="error"
      class="rounded-lg bg-destructive/10 px-4 py-3 text-sm font-medium text-destructive"
      role="alert"
    >
      {{ error }}
    </p>

    <ul v-else class="divide-y divide-border rounded-2xl border border-border bg-card p-1.5 shadow-card">
      <li v-for="session in sessions" :key="session.id" class="flex items-center gap-4 px-3.5 py-3.5">
        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-muted text-muted-foreground">
          <component :is="isMobile(session.userAgent) ? Smartphone : Monitor" class="size-5" />
        </span>
        <span class="flex min-w-0 flex-1 flex-col">
          <span class="font-medium">{{ device(session.userAgent) }}</span>
          <span class="truncate text-sm text-muted-foreground">
            Angemeldet am {{ when(session.createdAt) }} ·
            <code class="font-mono text-xs">{{ session.ipAddress ?? 'IP unbekannt' }}</code>
          </span>
        </span>
        <Badge v-if="session.current" variant="success">Dieses Gerät</Badge>
      </li>
      <li v-if="sessions.length === 0" class="px-4 py-8 text-center text-sm text-muted-foreground">
        Keine aktiven Sitzungen.
      </li>
    </ul>
  </div>
</template>
