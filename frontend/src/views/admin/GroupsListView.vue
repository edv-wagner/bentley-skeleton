<script setup lang="ts">
import { MoreHorizontal, Pencil, Plus, ShieldCheck, Trash2, UsersRound } from 'lucide-vue-next'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'

import {
  createGroup,
  deleteGroup,
  listGroupMembers,
  listGroups,
  setGroupMembers,
  setGroupRoles,
  updateGroup,
  type AdminGroup,
} from '@/api/admin/groups'
import { listRoles, type AdminRole } from '@/api/admin/roles'
import { listUsers } from '@/api/admin/users'
import InfoTip from '@/components/InfoTip.vue'
import PageHeader from '@/components/app/PageHeader.vue'
import ConfirmDialog from '@/components/data/ConfirmDialog.vue'
import DataTable, { type Column } from '@/components/data/DataTable.vue'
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
import { lostTheTarget, useListAction, wasRefused } from '@/composables/useListAction'
import { useToast } from '@/composables/useToast'
import { usePaginatedResource } from '@/composables/usePaginatedResource'
import { usePermission } from '@/composables/usePermission'

const toast = useToast()

const canCreate = usePermission('group.create')
const canUpdate = usePermission('group.update')
const canDelete = usePermission('group.delete')

const { items, loading, error, load, reload } = usePaginatedResource<AdminGroup>(() => listGroups())

// A failed write reads the list again, quietly (see useListAction).
const { busy, run } = useListAction(reload)

/** The role picker degrades to empty rather than failing the page when the caller lacks the read. */
const roles = ref<AdminRole[]>([])

onMounted(async () => {
  await load()

  try {
    roles.value = (await listRoles()).items
  } catch {
    roles.value = []
  }
})

const columns: Column[] = [
  { key: 'name', label: 'Gruppe' },
  { key: 'description', label: 'Beschreibung' },
  { key: 'roles', label: 'Rollen' },
  { key: 'memberCount', label: 'Mitglieder' },
  { key: 'actions', label: '', class: 'w-12 text-right' },
]

const createOpen = ref(false)
const form = ref({ name: '', description: '' })

async function submitCreate(): Promise<void> {
  const created = await run(
    () => createGroup(form.value.name.trim(), form.value.description.trim() || null),
    `${form.value.name.trim()} wurde angelegt.`,
  )

  if (created.ok) {
    createOpen.value = false
    form.value = { name: '', description: '' }
    await load()
  }
}

const editing = ref<AdminGroup | null>(null)
const editForm = ref({ name: '', description: '' })

function startEdit(group: AdminGroup): void {
  editing.value = group
  editForm.value = { name: group.name, description: group.description ?? '' }
}

async function submitEdit(): Promise<void> {
  const group = editing.value
  if (!group) return

  const saved = await run(
    () =>
      updateGroup(group.id, editForm.value.name.trim(), editForm.value.description.trim() || null),
    'Die Gruppe wurde gespeichert.',
  )

  if (saved.ok) {
    editing.value = null
    await load()
  } else if (lostTheTarget(saved)) {
    // Gone or no longer yours: the reason is in the toast. A taken name stays open to be fixed.
    editing.value = null
  }
}

const editingRoles = ref<AdminGroup | null>(null)
const selectedRoles = ref<string[]>([])

function startRoles(group: AdminGroup): void {
  editingRoles.value = group
  selectedRoles.value = [...group.roles]
}

function toggleRole(name: string): void {
  selectedRoles.value = selectedRoles.value.includes(name)
    ? selectedRoles.value.filter((r) => r !== name)
    : [...selectedRoles.value, name]
}

async function submitRoles(): Promise<void> {
  const group = editingRoles.value
  if (!group) return

  const saved = await run(
    () => setGroupRoles(group.id, selectedRoles.value),
    `${group.name} wurde aktualisiert.`,
  )

  if (saved.ok) {
    editingRoles.value = null
    await load()
  } else if (wasRefused(saved)) {
    // The draft was made against a group that is not what it was: reopening reads it afresh.
    editingRoles.value = null
  }
}

const editingMembers = ref<AdminGroup | null>(null)
const selectedMembers = ref<string[]>([])
const memberFilter = ref('')

const membersLoading = ref(false)

/** How many users one search shows. Narrow the search to reach the rest. */
const MEMBER_SEARCH_LIMIT = 50

/**
 * Every username this dialog has seen — current members and search hits alike — keyed by id.
 *
 * The user list is searched on the server now, so a search returns at most one page of hits
 * and a ticked member need not be among them. Saving REPLACES the membership, so the selected
 * members are rendered from this directory, never only from the latest search: each one stays
 * visible and ticked whatever was typed, and the save sends exactly what the admin sees.
 */
const knownUsers = ref(new Map<string, string>())
const searchHits = ref<string[]>([])
const searchTotal = ref(0)
const usersUnavailable = ref(false)

function remember(users: { id: string; username: string }[]): void {
  const next = new Map(knownUsers.value)
  for (const user of users) next.set(user.id, user.username)
  knownUsers.value = next
}

/**
 * The users this dialog keeps on screen whatever the search: the members it opened with, then
 * everyone the admin has ticked or un-ticked since. Pinned by "touched in this dialog", not by
 * "currently ticked" — an un-ticked member is exactly the person the save is about to drop, so
 * the admin must still see them, and be able to tick them again, without searching.
 */
const pinned = ref<string[]>([])

/**
 * The order the rows are drawn in. It is arranged when the members load and when a search
 * answers, and never by a toggle: a click only flips a box. Reordering on every toggle moved
 * the row under the pointer, so a second click at the same spot ticked someone else — and
 * group members inherit the group's roles.
 */
const rowOrder = ref<string[]>([])

function arrangeRows(): void {
  rowOrder.value = [
    ...pinned.value,
    ...searchHits.value.filter((id) => !pinned.value.includes(id)),
  ]
}

const memberRows = computed(() =>
  rowOrder.value.map((id) => ({ id, username: knownUsers.value.get(id) ?? id })),
)

let memberSearchRequest = 0

async function searchUsers(): Promise<void> {
  const current = ++memberSearchRequest

  try {
    const result = await listUsers({
      q: memberFilter.value.trim() || undefined,
      perPage: MEMBER_SEARCH_LIMIT,
    })
    if (current !== memberSearchRequest) return
    remember(result.items)
    searchHits.value = result.items.map((user) => user.id)
    searchTotal.value = result.total
    usersUnavailable.value = false
  } catch {
    if (current !== memberSearchRequest) return
    searchHits.value = []
    searchTotal.value = 0
    usersUnavailable.value = true
  }
  arrangeRows()
}

let memberSearchDebounce: ReturnType<typeof setTimeout> | undefined
watch(memberFilter, () => {
  if (!editingMembers.value || membersLoading.value) return
  clearTimeout(memberSearchDebounce)
  memberSearchDebounce = setTimeout(() => void searchUsers(), 250)
})

onUnmounted(() => clearTimeout(memberSearchDebounce))

/**
 * Open the picker with the current membership already ticked.
 *
 * Loading it matters more than it looks: saving REPLACES the membership, so a dialog that
 * opened empty would quietly empty the group the moment someone pressed save.
 */
async function startMembers(group: AdminGroup): Promise<void> {
  editingMembers.value = group
  memberFilter.value = ''
  selectedMembers.value = []
  searchHits.value = []
  pinned.value = []
  rowOrder.value = []
  membersLoading.value = true

  try {
    const current = await listGroupMembers(group.id)
    remember(current.items)
    selectedMembers.value = current.items.map((member) => member.id)
    pinned.value = [...current.items]
      .sort((a, b) => a.username.localeCompare(b.username))
      .map((member) => member.id)
    arrangeRows()
  } catch (error) {
    // Never leave the dialog open with an empty selection it might save over the top of.
    editingMembers.value = null
    toast.fromError(error, 'Die aktuellen Mitglieder konnten nicht geladen werden.')
    return
  } finally {
    membersLoading.value = false
  }

  await searchUsers()
}

function toggleMember(id: string): void {
  selectedMembers.value = selectedMembers.value.includes(id)
    ? selectedMembers.value.filter((m) => m !== id)
    : [...selectedMembers.value, id]
  // Pinned for the NEXT search; the rows on screen stay exactly where they are.
  if (!pinned.value.includes(id)) pinned.value = [...pinned.value, id]
}

async function submitMembers(): Promise<void> {
  const group = editingMembers.value
  if (!group) return

  const saved = await run(
    () => setGroupMembers(group.id, selectedMembers.value),
    `Die Mitglieder von ${group.name} wurden gespeichert.`,
  )

  if (saved.ok) {
    editingMembers.value = null
    await load()
  } else if (wasRefused(saved)) {
    editingMembers.value = null
  }
}

const deleting = ref<AdminGroup | null>(null)

async function confirmDelete(): Promise<void> {
  const group = deleting.value
  if (!group) return

  const result = await run(() => deleteGroup(group.id), `${group.name} wurde gelöscht.`)

  if (result.ok) {
    deleting.value = null
    await load()
  } else if (wasRefused(result)) {
    deleting.value = null
  }
}
</script>

<template>
  <div class="space-y-6">
    <PageHeader title="Gruppen">
      <template #info>
        Eine Gruppe fasst die Leute eines Teams zusammen. Jedes Mitglied bekommt die Rollen der
        Gruppe. Wer neu dazukommt, darf also sofort alles, was die Gruppe darf.
      </template>
      <template #actions>
        <Button v-if="canCreate" @click="createOpen = true"><Plus /> Neue Gruppe</Button>
      </template>
    </PageHeader>

    <DataTable
      :columns="columns"
      :rows="items"
      :loading="loading"
      :error="error"
      empty-title="Keine Gruppen angelegt"
      empty-description="Mit Gruppen erteilen Sie mehreren Personen auf einmal Zugriff."
      @retry="load()"
    >
      <template #cell:name="{ row }">
        <span class="font-medium">{{ row.name }}</span>
      </template>
      <template #cell:description="{ row }">
        <span class="text-muted-foreground">{{ row.description ?? 'Keine Beschreibung' }}</span>
      </template>
      <template #cell:roles="{ row }">
        <span v-if="row.roles.length === 0" class="text-xs text-muted-foreground">Keine</span>
        <div v-else class="flex flex-wrap gap-1">
          <Badge v-for="role in row.roles" :key="role" variant="secondary" class="font-mono">{{ role }}</Badge>
        </div>
      </template>
      <template #cell:memberCount="{ row }">{{ row.memberCount }}</template>

      <template #cell:actions="{ row }">
        <DropdownMenu v-if="canUpdate || canDelete">
          <DropdownMenuTrigger as-child>
            <Button variant="ghost" size="icon" :aria-label="`Aktionen für ${row.name}`">
              <MoreHorizontal />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent>
            <DropdownMenuItem v-if="canUpdate" @select="startEdit(row)">
              <Pencil /> Details bearbeiten
            </DropdownMenuItem>
            <DropdownMenuItem v-if="canUpdate" @select="startRoles(row)">
              <ShieldCheck /> Rollen…
            </DropdownMenuItem>
            <DropdownMenuItem v-if="canUpdate" @select="startMembers(row)">
              <UsersRound /> Mitglieder…
            </DropdownMenuItem>
            <template v-if="canDelete">
              <DropdownMenuSeparator />
              <DropdownMenuItem
                class="text-destructive data-highlighted:text-destructive"
                @select="deleting = row"
              >
                <Trash2 /> Löschen…
              </DropdownMenuItem>
            </template>
          </DropdownMenuContent>
        </DropdownMenu>
      </template>
    </DataTable>

    <Dialog v-model:open="createOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Neue Gruppe</DialogTitle>
          <DialogDescription
            >Rollen und Mitglieder hängen Sie nach dem Anlegen an.</DialogDescription
          >
        </DialogHeader>
        <form id="create-group" class="space-y-3" @submit.prevent="submitCreate">
          <div class="space-y-1.5">
            <div class="flex items-center gap-1">
              <Label for="group-name">Name</Label>
              <InfoTip class="-my-1">Kleinbuchstaben, Ziffern und Bindestriche.</InfoTip>
            </div>
            <Input id="group-name" v-model="form.name" placeholder="platform-team" />
          </div>
          <div class="space-y-1.5">
            <Label for="group-description">Beschreibung</Label>
            <Input id="group-description" v-model="form.description" placeholder="Optional" />
          </div>
        </form>
        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="createOpen = false">Abbrechen</Button>
          <Button type="submit" form="create-group" :disabled="busy || form.name.trim() === ''">
            {{ busy ? 'Bitte warten…' : 'Gruppe anlegen' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog :open="editing !== null" @update:open="(o: boolean) => !o && (editing = null)">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{{ editing?.name }} bearbeiten</DialogTitle>
          <DialogDescription>
            Anders als Rollennamen dürfen Sie Gruppennamen jederzeit ändern.
          </DialogDescription>
        </DialogHeader>
        <form id="edit-group" class="space-y-3" @submit.prevent="submitEdit">
          <div class="space-y-1.5">
            <Label for="edit-group-name">Name</Label>
            <Input id="edit-group-name" v-model="editForm.name" />
          </div>
          <div class="space-y-1.5">
            <Label for="edit-group-description">Beschreibung</Label>
            <Input id="edit-group-description" v-model="editForm.description" />
          </div>
        </form>
        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="editing = null">Abbrechen</Button>
          <Button type="submit" form="edit-group" :disabled="busy">
            {{ busy ? 'Bitte warten…' : 'Speichern' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog
      :open="editingRoles !== null"
      @update:open="(o: boolean) => !o && (editingRoles = null)"
    >
      <DialogContent class="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Rollen von {{ editingRoles?.name }}</DialogTitle>
          <DialogDescription>
            Jedes Mitglied bekommt diese Rollen. Sie können nur Rollen anhängen, deren Rechte Sie
            selbst haben.
          </DialogDescription>
        </DialogHeader>
        <div class="max-h-80 space-y-1 overflow-y-auto">
          <label
            v-for="role in roles"
            :key="role.id"
            class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-accent"
          >
            <input
              type="checkbox"
              class="size-4 accent-primary"
              :checked="selectedRoles.includes(role.name)"
              @change="toggleRole(role.name)"
            />
            <code class="font-mono text-xs">{{ role.name }}</code>
          </label>
          <p v-if="roles.length === 0" class="text-sm text-muted-foreground">
            Rollen lassen sich nicht laden. Dafür brauchen Sie die Berechtigung
            <code class="font-mono">role.read</code>.
          </p>
        </div>
        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="editingRoles = null">Abbrechen</Button>
          <Button :disabled="busy" @click="submitRoles">
            {{ busy ? 'Bitte warten…' : 'Rollen speichern' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog
      :open="editingMembers !== null"
      @update:open="(o: boolean) => !o && (editingMembers = null)"
    >
      <DialogContent class="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Mitglieder von {{ editingMembers?.name }}</DialogTitle>
          <DialogDescription>
            Wer beim Speichern nicht angehakt ist, fliegt aus der Gruppe und verliert sofort ihre
            Rechte.
          </DialogDescription>
        </DialogHeader>

        <Input
          v-model="memberFilter"
          placeholder="Benutzer suchen"
          aria-label="Benutzer suchen"
          :disabled="membersLoading"
        />

        <div class="max-h-80 space-y-1 overflow-y-auto">
          <label
            v-for="user in memberRows"
            :key="user.id"
            class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-accent"
          >
            <input
              type="checkbox"
              class="size-4 accent-primary"
              :checked="selectedMembers.includes(user.id)"
              @change="toggleMember(user.id)"
            />
            {{ user.username }}
          </label>
          <p v-if="usersUnavailable" class="text-sm text-muted-foreground">
            Benutzer lassen sich nicht laden. Dafür brauchen Sie die Berechtigung
            <code class="font-mono">user.read</code>.
          </p>
          <p v-else-if="searchTotal > searchHits.length" class="px-2 text-xs text-muted-foreground">
            {{ searchHits.length }} von {{ searchTotal }} Treffern. Grenzen Sie die Suche ein, um
            weitere zu finden.
          </p>
        </div>

        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="editingMembers = null"
            >Abbrechen</Button
          >
          <Button :disabled="busy" @click="submitMembers">
            {{ busy ? 'Bitte warten…' : 'Mitglieder speichern' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      :open="deleting !== null"
      :title="`${deleting?.name} löschen?`"
      description="Die Mitglieder verlieren sofort alle Rechte aus dieser Gruppe. Das lässt sich nicht rückgängig machen."
      confirm-label="Gruppe löschen"
      :busy="busy"
      @update:open="(o: boolean) => !o && (deleting = null)"
      @confirm="confirmDelete"
    />
  </div>
</template>
