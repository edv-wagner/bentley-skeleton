<script setup lang="ts">
import {
  ArrowLeft,
  ChevronDown,
  Copy,
  KeyRound,
  LockOpen,
  LogOut,
  Pencil,
  RotateCcw,
  ShieldCheck,
  ShieldOff,
  Trash2,
} from 'lucide-vue-next'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import { adminResetMfa, adminSetMfaRequired } from '@/api/auth'
import { listRoles, type AdminRole } from '@/api/admin/roles'
import {
  assignRole,
  changeUserStatus,
  clearSignInLocks,
  describeUser,
  eraseUser,
  resetUserPassword,
  revokeRole,
  revokeUserSessions,
  updateUser,
  USER_STATUSES,
  type AdminUserDetail,
  type UserStatus,
} from '@/api/admin/users'
import { ApiError } from '@/api/problem'
import InfoTip from '@/components/InfoTip.vue'
import ConfirmDialog from '@/components/data/ConfirmDialog.vue'
import EmptyState from '@/components/data/EmptyState.vue'
import ErrorState from '@/components/data/ErrorState.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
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
import { Skeleton } from '@/components/ui/skeleton'
import { useAsyncAction, type ActionResult } from '@/composables/useAsyncAction'
import { useCopyToClipboard } from '@/composables/useCopyToClipboard'
import { usePermission } from '@/composables/usePermission'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const { busy, run: runAction } = useAsyncAction()
const { copy } = useCopyToClipboard()

const canUpdate = usePermission('user.update')
const canDelete = usePermission('user.delete')
const canGrant = usePermission('permission.grant')
const canRevoke = usePermission('permission.revoke')

const id = String(route.params.id)
const user = ref<AdminUserDetail | null>(null)
const roles = ref<AdminRole[]>([])
const loading = ref(true)
const error = ref<unknown>(null)

/** The server answered about this account: gone or not visible (404), or refused outright (403). */
const statusOf = (caught: unknown): number | null => (caught instanceof ApiError ? caught.status : null)

/** Gone, or not visible to this caller: the API answers both the same way, on purpose. */
const gone = computed(() => statusOf(error.value) === 404)

/**
 * Load the account.
 *
 * `quiet` is the reload after a refused action: no skeleton, and a failure only replaces the page
 * when it says something about the account itself (it is gone, or no longer yours to see). A
 * network hiccup during that reload must not blank a screen that was fine a moment ago.
 */
async function load(quiet = false): Promise<void> {
  if (!quiet) {
    loading.value = true
    error.value = null
  }

  try {
    user.value = await describeUser(id)
    error.value = null
  } catch (caught) {
    const status = statusOf(caught)

    if (status === 403) {
      // Not a table that failed to load: this whole page is not this person's to open.
      await router.replace({ name: 'admin-forbidden' })
      return
    }

    if (!quiet || status === 404) {
      user.value = null
      error.value = caught
    }
  } finally {
    loading.value = false
  }
}

/**
 * Every write on this page goes through here.
 *
 * Whatever the server decided, the screen is reloaded afterwards when the write failed: a refused
 * action (403, 404, 409) says the page was showing something that is no longer true, or that the
 * change cannot happen, and in both cases the truthful screen is the one read back from the
 * server. The reason itself is the toast `run` already raised.
 */
async function run<T>(action: () => Promise<T>, successMessage: string): Promise<ActionResult<T>> {
  const result = await runAction(action, successMessage)

  if (!result.ok) {
    await load(true)
  }

  return result
}

/** The server refused this change, as opposed to failing to reach it: retrying will not help. */
const refused = (result: ActionResult<unknown>): boolean =>
  !result.ok && [403, 404, 409].includes(statusOf(result.error) ?? 0)

onMounted(async () => {
  await load()

  // The role picker is a convenience; a caller may hold user.read without role.read.
  try {
    roles.value = (await listRoles()).items
  } catch {
    roles.value = []
  }
})

const isSelf = (): boolean => user.value?.id === auth.user?.id

const copyId = (id: string): Promise<boolean> =>
  copy(id, 'ID kopiert.', 'Die ID steht vollständig auf dieser Seite und lässt sich markieren.')

const editOpen = ref(false)
const usernameDraft = ref('')

function startEdit(): void {
  usernameDraft.value = user.value?.username ?? ''
  editOpen.value = true
}

async function submitEdit(): Promise<void> {
  const saved = await run(
    () => updateUser(id, usernameDraft.value.trim()),
    'Der Benutzername wurde geändert.',
  )

  if (saved.ok) {
    editOpen.value = false
    await load()
  }
}

async function setStatus(status: UserStatus): Promise<void> {
  // A whole sentence per outcome rather than a verb slotted into a template: German puts the
  // participle at the end, so an assembled `${verb} this account` cannot be made to read.
  const message =
    status === 'suspended' ? 'Dieses Konto wurde gesperrt.' : 'Dieses Konto wurde entsperrt.'

  if ((await run(() => changeUserStatus(id, status), message)).ok) {
    await load()
  }
}

async function toggleRole(role: string, held: boolean, event: Event): Promise<void> {
  const action = held
    ? async () => void (await revokeRole(id, role))
    : async () => void (await assignRole(id, role))

  const result = await run(action, held ? `${role} wurde entzogen.` : `${role} wurde zugewiesen.`)

  if (result.ok) {
    // Reload rather than patching locally: the effective permission list is computed by the
    // resolver, and roles inherited through a group would not follow a local edit.
    await load()
  } else if (event.target instanceof HTMLInputElement) {
    // The browser already flipped the box. When the write failed the role is as it was, but the
    // value the template binds did not change, so Vue sees nothing to patch and the box would
    // keep lying until the next reload.
    event.target.checked = held
  }
}

/**
 * Whether there is anything to lift: a lock that has not run out (account-wide or on a source), or
 * failures that are still counted towards one.
 */
const hasLocks = computed<boolean>(() => {
  const security = user.value?.security
  if (!security) return false

  const lockedUntil = security.lockedUntil === null ? 0 : new Date(security.lockedUntil).getTime()

  return lockedUntil > Date.now() || security.sourceLocks.length > 0 || security.failedLoginCount > 0
})

async function liftLocks(): Promise<void> {
  const result = await run(() => clearSignInLocks(id), 'Die Anmeldesperren dieses Kontos wurden aufgehoben.')

  if (result.ok) {
    await load()
  }
}

async function endSessions(): Promise<void> {
  const result = await run(() => revokeUserSessions(id), 'Dieser Benutzer wurde überall abgemeldet.')

  if (result.ok) {
    await load()
  }
}

// --- MFA-Verwaltung (ADR-0026) ---------------------------------------------------------------

const mfaResetOpen = ref(false)

async function toggleMfaRequired(): Promise<void> {
  const next = !(user.value?.security.mfaRequired ?? false)
  const message = next
    ? 'Zwei-Faktor ist für dieses Konto jetzt Pflicht.'
    : 'Zwei-Faktor ist für dieses Konto keine Pflicht mehr.'

  if ((await run(() => adminSetMfaRequired(id, next), message)).ok) {
    await load()
  }
}

async function confirmResetMfa(): Promise<void> {
  const result = await run(() => adminResetMfa(id), 'Zwei-Faktor wurde zurückgesetzt.')

  if (result.ok) {
    mfaResetOpen.value = false
    await load()
  } else if (refused(result)) {
    mfaResetOpen.value = false
  }
}

const eraseOpen = ref(false)

async function confirmErase(): Promise<void> {
  const result = await run(() => eraseUser(id), 'Das Konto wurde gelöscht.')

  if (result.ok) {
    eraseOpen.value = false
    await router.push({ name: 'admin-users' })
  } else if (refused(result)) {
    eraseOpen.value = false
  }
}

interface ResetResult {
  id: string
  username: string
  temporaryPassword: string
}

const resetOpen = ref(false)
const resetResult = ref<ResetResult | null>(null)
const copied = ref(false)

async function submitResetPassword(): Promise<void> {
  const result = await run(() => resetUserPassword(id), '')

  if (result.ok) {
    resetResult.value = result.value
    copied.value = false
    resetOpen.value = false
    await load()
  } else if (refused(result)) {
    // The reason is in the toast; leaving the dialog open would cover it.
    resetOpen.value = false
  }
}

async function copyTemporaryPassword(): Promise<void> {
  if (!resetResult.value) return
  try {
    await navigator.clipboard.writeText(resetResult.value.temporaryPassword)
    copied.value = true
  } catch {
    copied.value = false
  }
}

const statusVariant: Record<UserStatus, 'success' | 'warning' | 'destructive' | 'secondary'> = {
  active: 'success',
  suspended: 'destructive',
  anonymised: 'secondary',
}

const statusLabel = (value: UserStatus): string =>
  USER_STATUSES.find((s) => s.value === value)?.label ?? value

const formatDateTime = (iso: string | null, empty = 'nie'): string =>
  iso === null ? empty : new Date(iso).toLocaleString('de-DE')
</script>

<template>
  <div class="space-y-6">
    <Button
      v-if="!gone"
      variant="ghost"
      size="sm"
      class="-ml-3 text-muted-foreground"
      @click="router.push({ name: 'admin-users' })"
    >
      <ArrowLeft /> Zurück zu den Benutzern
    </Button>

    <!--
      A 404 is an answer, not a failure: the account was deleted, or this caller may not see it
      (the API says the same for both). Retrying would only ask again, so there is no retry here,
      and no toast either, because nothing went wrong.
    -->
    <EmptyState v-if="gone" title="Diesen Benutzer gibt es nicht mehr.">
      <div class="mt-2 flex items-center gap-1.5">
        <Button variant="outline" @click="router.push({ name: 'admin-users' })">
          <ArrowLeft /> Zurück zu den Benutzern
        </Button>
        <InfoTip>
          Das Konto wurde gelöscht, oder es ist für Sie nicht sichtbar. Beides sieht für Sie
          gleich aus.
        </InfoTip>
      </div>
    </EmptyState>

    <ErrorState v-else-if="error" :error="error" @retry="load()" />

    <div v-else-if="loading" class="space-y-4">
      <Skeleton class="h-9 w-72" />
      <Skeleton class="h-48 w-full" />
    </div>

    <template v-else-if="user">
      <section
        class="flex flex-wrap items-center gap-5 rounded-2xl border border-border bg-card p-6 shadow-card"
      >
        <span
          class="grid size-16 shrink-0 place-items-center rounded-full bg-primary text-xl font-semibold text-primary-foreground"
          aria-hidden="true"
        >
          {{ user.username.slice(0, 2).toUpperCase() }}
        </span>
        <div class="min-w-0 flex-1 space-y-1.5">
          <h1 class="truncate text-2xl font-semibold tracking-tight">{{ user.username }}</h1>
          <div class="flex flex-wrap items-center gap-2">
            <Badge dot :variant="statusVariant[user.status]">{{ statusLabel(user.status) }}</Badge>
            <Badge v-if="user.security.mfaEnrolled" variant="success">Zwei-Faktor aktiv</Badge>
            <span v-if="isSelf()" class="text-sm text-muted-foreground">Ihr eigenes Konto</span>
          </div>
        </div>

        <div v-if="!isSelf() && (canUpdate || canDelete)" class="flex flex-wrap gap-2">
          <Button v-if="canUpdate" variant="outline" :disabled="busy" @click="resetOpen = true">
            <KeyRound /> Passwort zurücksetzen
          </Button>

          <DropdownMenu>
            <DropdownMenuTrigger as-child>
              <Button variant="outline" :disabled="busy">Weitere Aktionen <ChevronDown /></Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent class="w-64">
              <template v-if="canUpdate">
                <DropdownMenuItem @select="startEdit"><Pencil /> Benutzername ändern</DropdownMenuItem>
                <DropdownMenuItem @select="endSessions"><LogOut /> Überall abmelden</DropdownMenuItem>
                <DropdownMenuItem :disabled="!hasLocks" @select="liftLocks">
                  <LockOpen /> Anmeldesperren aufheben
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem @select="toggleMfaRequired">
                  <component :is="user.security.mfaRequired ? ShieldOff : ShieldCheck" />
                  {{ user.security.mfaRequired ? 'Zwei-Faktor nicht mehr verlangen' : 'Zwei-Faktor verlangen' }}
                </DropdownMenuItem>
                <DropdownMenuItem :disabled="!user.security.mfaEnrolled" @select="mfaResetOpen = true">
                  <RotateCcw /> Zwei-Faktor zurücksetzen
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                  v-if="user.status !== 'suspended' && user.status !== 'anonymised'"
                  @select="setStatus('suspended')"
                >
                  <ShieldOff /> Sperren
                </DropdownMenuItem>
                <DropdownMenuItem v-if="user.status === 'suspended'" @select="setStatus('active')">
                  <ShieldCheck /> Entsperren
                </DropdownMenuItem>
              </template>
              <template v-if="canDelete && user.status !== 'anonymised'">
                <DropdownMenuSeparator />
                <DropdownMenuItem
                  class="text-destructive data-highlighted:text-destructive"
                  @select="eraseOpen = true"
                >
                  <Trash2 /> Löschen…
                </DropdownMenuItem>
              </template>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </section>

      <div class="grid gap-5 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Konto</CardTitle>
          </CardHeader>
          <CardContent>
            <dl class="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2.5 text-sm">
              <!--
                In full, unlike the list, which abbreviates to fit a column. This is the page
                someone opens to quote the id into a ticket or a query, so the whole value has
                to be selectable by hand as well as copyable by button.
              -->
              <dt class="text-muted-foreground">ID</dt>
              <dd>
                <button
                  type="button"
                  class="group inline-flex cursor-pointer items-start gap-1.5 text-left hover:text-foreground"
                  :aria-label="`ID von ${user.username} kopieren`"
                  title="Zum Kopieren klicken"
                  @click="copyId(user.id)"
                >
                  <code class="break-words font-mono text-xs leading-5">{{ user.id }}</code>
                  <Copy class="mt-0.5 size-3.5 shrink-0 text-muted-foreground group-hover:text-foreground" />
                </button>
              </dd>
              <dt class="text-muted-foreground">Erstellt</dt>
              <dd>{{ formatDateTime(user.createdAt) }}</dd>
              <dt class="text-muted-foreground">Passwort geändert</dt>
              <dd>{{ formatDateTime(user.security.passwordChangedAt) }}</dd>
              <dt class="text-muted-foreground">Fehlversuche</dt>
              <dd>{{ user.security.failedLoginCount }}</dd>
              <dt class="text-muted-foreground">Gesperrt bis</dt>
              <dd>{{ formatDateTime(user.security.lockedUntil, 'nicht gesperrt') }}</dd>
              <dt class="flex items-center gap-1 text-muted-foreground">
                Sperren pro Adresse
                <InfoTip class="-my-1">
                  Wer sich mehrfach falsch anmeldet, sperrt nur die eigene Adresse aus, nicht das
                  Konto. Angezeigt wird der Anfang einer Kennung, nicht die Adresse selbst. Mit
                  „Anmeldesperren aufheben“ gelten alle Sperren und Fehlversuche dieses Kontos als
                  erledigt.
                </InfoTip>
              </dt>
              <dd data-testid="source-locks">
                <span v-if="user.security.sourceLocks.length === 0">keine</span>
                <ul v-else class="space-y-1">
                  <li v-for="lock in user.security.sourceLocks" :key="lock.source">
                    <code class="font-mono text-xs">{{ lock.source }}</code>,
                    {{ lock.failedCount }} Fehlversuche, bis {{ formatDateTime(lock.lockedUntil) }}
                  </li>
                </ul>
              </dd>
              <dt class="text-muted-foreground">Zwei-Faktor</dt>
              <dd>
                {{ user.security.mfaEnrolled ? 'eingerichtet' : 'nicht eingerichtet' }}{{
                  user.security.mfaRequired ? ', verpflichtend' : ''
                }}
              </dd>
              <dt class="flex items-center gap-1 text-muted-foreground">
                ACL-Version
                <InfoTip class="-my-1">
                  Steigt bei jeder Änderung an den Rechten dieser Person. Dadurch gilt eine
                  Änderung schon bei ihrer nächsten Anfrage.
                </InfoTip>
              </dt>
              <dd class="tabular-nums">{{ user.aclVersion }}</dd>
            </dl>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <div class="flex items-center gap-1.5">
              <CardTitle>Gruppen</CardTitle>
              <InfoTip class="-my-1">
                Gruppen verwalten Sie auf der Gruppenseite. Jedes Mitglied bekommt die Rollen
                seiner Gruppen dazu.
              </InfoTip>
            </div>
          </CardHeader>
          <CardContent class="flex flex-wrap gap-1.5">
            <Badge v-for="group in user.access.groups" :key="group" variant="secondary">{{ group }}</Badge>
            <span v-if="user.access.groups.length === 0" class="text-sm text-muted-foreground">
              In keiner Gruppe
            </span>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <div class="flex items-center gap-1.5">
              <CardTitle>Rollen</CardTitle>
              <InfoTip class="-my-1">
                Nur Rollen, die diesem Konto direkt zugewiesen sind. Rollen aus Gruppen sehen Sie
                bei den effektiven Berechtigungen.
              </InfoTip>
            </div>
          </CardHeader>
          <CardContent class="space-y-1">
            <label
              v-for="role in roles"
              :key="role.id"
              class="flex items-center gap-2.5 rounded-lg px-2 py-1.5 text-sm"
              :class="canGrant || canRevoke ? 'cursor-pointer hover:bg-accent' : ''"
            >
              <input
                type="checkbox"
                class="size-4 accent-primary"
                :checked="user.access.roles.includes(role.name)"
                :disabled="busy || isSelf() || !(user.access.roles.includes(role.name) ? canRevoke : canGrant)"
                @change="toggleRole(role.name, user.access.roles.includes(role.name), $event)"
              />
              <code class="font-mono text-xs">{{ role.name }}</code>
            </label>
            <p v-if="roles.length === 0" class="text-sm text-muted-foreground">
              Rollen lassen sich nicht laden. Dafür brauchen Sie die Berechtigung
              <code class="font-mono">role.read</code>.
            </p>
            <p v-else-if="isSelf()" class="pt-1 text-xs text-muted-foreground">
              Ihre eigenen Rollen können Sie nicht ändern.
            </p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <div class="flex items-center gap-1.5">
              <CardTitle>Effektive Berechtigungen</CardTitle>
              <InfoTip class="-my-1">
                Was diese Person tatsächlich darf: ihre eigenen Rollen plus alles aus ihren
                Gruppen. Berechnet wird das genauso, wie der Server bei jeder Anfrage prüft.
              </InfoTip>
            </div>
          </CardHeader>
          <CardContent class="flex flex-wrap gap-1.5">
            <Badge
              v-for="permission in user.access.effectivePermissions"
              :key="permission"
              variant="outline"
              class="font-mono"
            >
              {{ permission }}
            </Badge>
            <span v-if="user.access.effectivePermissions.length === 0" class="text-sm text-muted-foreground">
              Keine allgemeinen Berechtigungen
            </span>
          </CardContent>
        </Card>
      </div>
    </template>

    <Dialog v-model:open="editOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Benutzernamen ändern</DialogTitle>
          <DialogDescription>
            Groß- und Kleinschreibung spielt beim Vergleich keine Rolle.
          </DialogDescription>
        </DialogHeader>
        <form id="edit-user" class="space-y-2" @submit.prevent="submitEdit">
          <Label for="user-username">Benutzername</Label>
          <Input id="user-username" v-model="usernameDraft" type="text" autocomplete="off" />
        </form>
        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="editOpen = false">Abbrechen</Button>
          <Button type="submit" form="edit-user" :disabled="busy || usernameDraft.trim() === ''">
            {{ busy ? 'Bitte warten…' : 'Speichern' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!--
      Confirm before resetting: the reset generates a one-time password that cannot be
      retrieved again, so it should be a deliberate act.
    -->
    <Dialog :open="resetOpen" @update:open="(o: boolean) => !o && (resetOpen = false)">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Passwort für {{ user?.username }} zurücksetzen</DialogTitle>
          <DialogDescription>
            Das alte Passwort gilt sofort nicht mehr. Sie bekommen ein Übergangspasswort, das Sie
            nur einmal sehen. Am besten ist die Person gerade erreichbar.
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" :disabled="busy" @click="resetOpen = false">Abbrechen</Button>
          <Button variant="destructive" :disabled="busy" @click="submitResetPassword">
            {{ busy ? 'Bitte warten…' : 'Passwort zurücksetzen' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!--
      The one-time temporary password. The API returns it exactly once and never again; it is
      not persisted server-side. Closing this dialog without copying it means only another reset
      can recover it.
    -->
    <Dialog
      :open="resetResult !== null"
      @update:open="(o: boolean) => !o && (resetResult = null)"
    >
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Übergangspasswort für {{ resetResult?.username }}</DialogTitle>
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
            {{ resetResult?.temporaryPassword }}
          </code>
          <Button class="w-full" @click="copyTemporaryPassword">
            {{ copied ? 'Kopiert' : 'In die Zwischenablage kopieren' }}
          </Button>
        </div>
        <DialogFooter>
          <Button variant="outline" @click="resetResult = null">Fertig</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      v-model:open="eraseOpen"
      :title="`${user?.username} löschen?`"
      description="Das Konto wird anonymisiert und alle seine Sitzungen enden. Das Audit-Protokoll bleibt, die persönlichen Daten sind danach weg. Das lässt sich nicht rückgängig machen."
      confirm-label="Konto löschen"
      confirm-phrase="LÖSCHEN"
      :busy="busy"
      @confirm="confirmErase"
    />

    <!--
      Resetting strips the user's factor and clears any admin-enforced requirement, ending every
      session so the next login starts clean. A deliberate act: the user must re-enroll from
      their account screen.
    -->
    <ConfirmDialog
      v-model:open="mfaResetOpen"
      :title="`Zwei-Faktor für ${user?.username} zurücksetzen?`"
      description="Der zweite Faktor wird entfernt und eine Pflicht dazu aufgehoben. Alle Sitzungen dieser Person enden."
      confirm-label="Zurücksetzen"
      :busy="busy"
      @confirm="confirmResetMfa"
    />
  </div>
</template>