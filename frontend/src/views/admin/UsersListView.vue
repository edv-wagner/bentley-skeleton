<script setup lang="ts">
import { MoreHorizontal, Pencil, Plus, Search, ShieldOff, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, onMounted, ref } from 'vue'

import {
  changeUserStatus,
  createUser,
  eraseUser,
  listUsers,
  USER_STATUSES,
  type AdminUser,
  type CreatedUser,
  type UserStatus,
} from '@/api/admin/users'
import PageHeader from '@/components/app/PageHeader.vue'
import ConfirmDialog from '@/components/data/ConfirmDialog.vue'
import DataTable, { type Column } from '@/components/data/DataTable.vue'
import DataTablePagination from '@/components/data/DataTablePagination.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { useCopyToClipboard } from '@/composables/useCopyToClipboard'
import { useListAction, wasRefused } from '@/composables/useListAction'
import { usePermission } from '@/composables/usePermission'
import { usePaginatedResource } from '@/composables/usePaginatedResource'
import { cn } from '@/lib/utils'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const { copy } = useCopyToClipboard()

// Display only (INV-16). Every one of these endpoints re-checks server-side.
const canCreate = usePermission('user.create')
const canUpdate = usePermission('user.update')
const canDelete = usePermission('user.delete')

const filters = ref<Record<string, string | undefined>>({ q: '', status: undefined })

const { items, page, perPage, total, loading, error, load, reload } = usePaginatedResource<AdminUser>(
  ({ page, perPage }) =>
    listUsers({
      page,
      perPage,
      q: filters.value.q || undefined,
      status: (filters.value.status as UserStatus | undefined) || undefined,
    }),
  filters,
)

// A failed write reads the list again, quietly (see useListAction).
const { busy, run } = useListAction(reload)

onMounted(() => void load())

const createOpen = ref(false)
const newUsername = ref('')
const createdUser = ref<CreatedUser | null>(null)
const copied = ref(false)

async function submitCreate(): Promise<void> {
  const created = await run(() => createUser(newUsername.value.trim()), '')

  if (created.ok) {
    createOpen.value = false
    newUsername.value = ''
    createdUser.value = created.value
    copied.value = false
    await load()
  }
}

async function copyTemporaryPassword(): Promise<void> {
  if (!createdUser.value) return
  try {
    await navigator.clipboard.writeText(createdUser.value.temporaryPassword)
    copied.value = true
  } catch {
    // Clipboard may be unavailable (e.g. insecure context); leave the value visible for manual copy.
    copied.value = false
  }
}

async function setStatus(user: AdminUser, status: UserStatus): Promise<void> {
  // A whole sentence per outcome rather than a verb slotted into a template: German puts the
  // participle at the end, so an assembled `${verb} ${username}` cannot be made to read.
  const message =
    status === 'suspended'
      ? `${user.username} wurde gesperrt.`
      : `${user.username} wurde entsperrt.`

  if ((await run(() => changeUserStatus(user.id, status), message)).ok) {
    await load()
  }
}

const eraseTarget = ref<AdminUser | null>(null)

async function confirmErase(): Promise<void> {
  const target = eraseTarget.value
  if (!target) return

  const result = await run(() => eraseUser(target.id), `${target.username} wurde gelöscht.`)

  if (result.ok) {
    eraseTarget.value = null
    await load()
  } else if (wasRefused(result)) {
    // The reason is in the toast; leaving the confirmation open would cover it.
    eraseTarget.value = null
  }
}

const columns = computed<Column[]>(() => [
  { key: 'username', label: 'Benutzer', class: 'pl-5' },
  { key: 'status', label: 'Status' },
  { key: 'id', label: 'ID', class: 'w-40' },
  { key: 'createdAt', label: 'Erstellt', class: 'text-muted-foreground' },
  { key: 'actions', label: '', class: 'w-14 pr-4 text-right' },
])

const statusVariant: Record<UserStatus, 'success' | 'warning' | 'destructive' | 'secondary'> = {
  active: 'success',
  suspended: 'destructive',
  anonymised: 'secondary',
}

const statusLabel = (value: UserStatus): string =>
  USER_STATUSES.find((s) => s.value === value)?.label ?? value

const formatDate = (iso: string): string => new Date(iso).toLocaleDateString('de-DE')

/** The segmented status filter. `undefined` is "all", which the API reads as no filter. */
const statusSegments: { value: UserStatus | undefined; label: string }[] = [
  { value: undefined, label: 'Alle' },
  ...USER_STATUSES,
]

/**
 * The TAIL of the UUID, not the head.
 *
 * These ids are UUIDv7, whose leading bytes are a timestamp: accounts created in the same
 * moment share them. The demo fixtures all begin `01a0346c-0`, so a leading-8 abbreviation
 * rendered three identical-looking rows — precisely the thing this column exists to prevent.
 * The final group is the random part and differs per row.
 *
 * The full value is on the `title` and one click away in the clipboard. Rendering all 36
 * characters would squeeze every other column for an identifier read far less often than it
 * is copied.
 */
const shortId = (id: string): string => `…${id.slice(-12)}`

const copyId = (id: string): Promise<boolean> =>
  copy(id, 'ID kopiert.', 'Die vollständige ID steht auch auf der Detailseite.')

const isSelf = (user: AdminUser): boolean => user.id === auth.user?.id

/**
 * Whether the destructive actions are worth offering.
 *
 * The server refuses both cases anyway — you cannot suspend or erase yourself, and an
 * anonymised account is terminal — so this only avoids showing a menu item that is guaranteed
 * to fail. Opening the record stays available for everyone.
 */
const actionable = (user: AdminUser): boolean =>
  !isSelf(user) && user.status !== 'anonymised'
</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Benutzer">
      <template #info>
        Sie sehen jedes Konto, das Sie lesen dürfen. Die Liste prüft dieselben Regeln wie ein
        direkter Aufruf. Was hier fehlt, würde Ihnen also auch dort verweigert.
      </template>
      <template #actions>
        <Button v-if="canCreate" @click="createOpen = true"><Plus /> Neuer Benutzer</Button>
      </template>
    </PageHeader>

    <div class="flex flex-wrap items-center gap-3">
      <div class="relative min-w-56 flex-1 sm:max-w-sm">
        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
        <Input
          v-model="filters.q"
          class="pl-9"
          placeholder="Nach Benutzername oder ID suchen"
          aria-label="Benutzer nach Benutzername oder ID durchsuchen"
        />
      </div>

      <div
        role="group"
        aria-label="Nach Status filtern"
        class="inline-flex gap-0.5 rounded-xl border border-border bg-muted p-1"
      >
        <button
          v-for="segment in statusSegments"
          :key="segment.label"
          type="button"
          :aria-pressed="filters.status === segment.value"
          :class="
            cn(
              'h-8 cursor-pointer rounded-lg px-3 text-sm font-medium transition-colors',
              filters.status === segment.value
                ? 'bg-card text-foreground shadow-sm'
                : 'text-muted-foreground hover:text-foreground',
            )
          "
          @click="filters.status = segment.value"
        >
          {{ segment.label }}
        </button>
      </div>
    </div>

    <DataTable
      :columns="columns"
      :rows="items"
      :loading="loading"
      :error="error"
      empty-title="Keine Benutzer passen zu diesem Filter"
      empty-description="Gesucht wird in Benutzername und ID, auch ein Teil der ID reicht. Versuchen Sie einen anderen Begriff oder einen anderen Status."
      @retry="load()"
    >
      <template #cell:id="{ row }">
        <button
          type="button"
          class="cursor-pointer whitespace-nowrap rounded-md border border-border bg-background px-2 py-0.5 font-mono text-xs text-muted-foreground transition-colors hover:text-foreground"
          :title="`${row.id} (zum Kopieren klicken)`"
          :aria-label="`ID von ${row.username} kopieren`"
          @click="copyId(row.id)"
        >
          {{ shortId(row.id) }}
        </button>
      </template>

      <template #cell:username="{ row }">
        <div class="flex items-center gap-3">
          <span
            class="grid size-9 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary"
            aria-hidden="true"
          >
            {{ row.username.slice(0, 2).toUpperCase() }}
          </span>
          <RouterLink
            :to="{ name: 'admin-user', params: { id: row.id } }"
            class="font-medium hover:underline"
          >
            {{ row.username }}
          </RouterLink>
          <span v-if="isSelf(row)" class="text-xs text-muted-foreground">(Sie)</span>
        </div>
      </template>
      <template #cell:status="{ row }">
        <Badge dot :variant="statusVariant[row.status]">{{ statusLabel(row.status) }}</Badge>
      </template>
      <template #cell:createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>

      <template #cell:actions="{ row }">
        <DropdownMenu>
          <DropdownMenuTrigger as-child>
            <Button variant="ghost" size="icon" :aria-label="`Aktionen für ${row.username}`">
              <MoreHorizontal />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent>
            <DropdownMenuItem as-child>
              <RouterLink :to="{ name: 'admin-user', params: { id: row.id } }">
                <Pencil /> Öffnen
              </RouterLink>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
              v-if="canUpdate && actionable(row) && row.status !== 'suspended'"
              @select="setStatus(row, 'suspended')"
            >
              <ShieldOff /> Sperren
            </DropdownMenuItem>
            <DropdownMenuItem
              v-if="canUpdate && actionable(row) && row.status === 'suspended'"
              @select="setStatus(row, 'active')"
            >
              <ShieldCheck /> Entsperren
            </DropdownMenuItem>
            <template v-if="canDelete && actionable(row)">
              <DropdownMenuSeparator />
              <DropdownMenuItem
                class="text-destructive data-highlighted:text-destructive"
                @select="eraseTarget = row"
              >
                <Trash2 /> Löschen…
              </DropdownMenuItem>
            </template>
          </DropdownMenuContent>
        </DropdownMenu>
      </template>
    </DataTable>

    <DataTablePagination
      v-model:page="page"
      :per-page="perPage"
      :total="total"
      :loading="loading"
    />

    <Dialog v-model:open="createOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Neuer Benutzer</DialogTitle>
          <DialogDescription>
            Das Konto bekommt ein Übergangspasswort. Sie sehen es nur einmal, direkt nach dem
            Anlegen.
          </DialogDescription>
        </DialogHeader>

        <form id="create-user" class="space-y-2" @submit.prevent="submitCreate">
          <Label for="new-user-username">Benutzername</Label>
          <Input
            id="new-user-username"
            v-model="newUsername"
            type="text"
            autocomplete="off"
            placeholder="jdoe"
          />
        </form>

        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="createOpen = false">Abbrechen</Button>
          <Button type="submit" form="create-user" :disabled="busy || newUsername.trim() === ''">
            {{ busy ? 'Bitte warten…' : 'Benutzer anlegen' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!--
      The one-time temporary password. The API returns it exactly once and never again; it is
      not persisted server-side. Closing this dialog without copying it means only an admin
      reset can recover it.
    -->
    <Dialog :open="createdUser !== null" @update:open="(o: boolean) => !o && (createdUser = null)">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Übergangspasswort für {{ createdUser?.username }}</DialogTitle>
          <DialogDescription>
            Geben Sie es jetzt weiter. Später lässt es sich nicht mehr abrufen.
          </DialogDescription>
        </DialogHeader>
        <div class="space-y-3">
          <p class="rounded-lg bg-warning/10 px-3.5 py-2.5 text-sm font-medium text-warning">
            Sie sehen dieses Passwort nur jetzt.
          </p>
          <code
            class="block break-all rounded-lg border border-dashed border-border bg-background px-3.5 py-3 font-mono text-[0.9375rem] tracking-wide"
          >
            {{ createdUser?.temporaryPassword }}
          </code>
          <Button class="w-full" @click="copyTemporaryPassword">
            {{ copied ? 'Kopiert' : 'In die Zwischenablage kopieren' }}
          </Button>
        </div>
        <DialogFooter>
          <Button variant="outline" @click="createdUser = null">Fertig</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      :open="eraseTarget !== null"
      :title="`${eraseTarget?.username} löschen?`"
      description="Das Konto wird anonymisiert und alle seine Sitzungen enden. Das Audit-Protokoll bleibt, die persönlichen Daten sind danach weg. Das lässt sich nicht rückgängig machen."
      confirm-label="Konto löschen"
      confirm-phrase="LÖSCHEN"
      :busy="busy"
      @update:open="(open: boolean) => !open && (eraseTarget = null)"
      @confirm="confirmErase"
    />
  </div>
</template>