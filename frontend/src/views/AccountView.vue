<script setup lang="ts">
import { Download, LogOut, MonitorSmartphone, ShieldCheck } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import { changePassword, confirmMfa, disableMfa, enrolMfa, eraseMyAccount, exportMyData, type MfaEnrollment } from '@/api/auth'
import { ApiError } from '@/api/problem'
import FormField from '@/components/FormField.vue'
import InfoTip from '@/components/InfoTip.vue'
import ConfirmDialog from '@/components/data/ConfirmDialog.vue'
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
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import OtpInput from '@/components/OtpInput.vue'
import ReauthenticationFields from '@/components/ReauthenticationFields.vue'
import { cn } from '@/lib/utils'
import { useAuthStore } from '@/stores/auth'
import { useCopyToClipboard } from '@/composables/useCopyToClipboard'

const auth = useAuthStore()
const router = useRouter()
const { copy } = useCopyToClipboard()

const busy = ref<string | null>(null)
const error = ref<string | null>(null)
const notice = ref<string | null>(null)
const confirmErase = ref('')

const currentPassword = ref('')
const newPassword = ref('')
const confirmNewPassword = ref('')
const passwordError = ref<string | null>(null)
const passwordNotice = ref<string | null>(null)

const newPasswordMismatch = computed(
  () => confirmNewPassword.value !== '' && newPassword.value !== confirmNewPassword.value,
)

const canChangePassword = computed(
  () =>
    currentPassword.value !== '' &&
    newPassword.value !== '' &&
    newPassword.value === confirmNewPassword.value,
)

async function submitChangePassword(): Promise<void> {
  passwordError.value = null
  passwordNotice.value = null

  if (newPassword.value !== confirmNewPassword.value) {
    passwordError.value = 'Die beiden neuen Passwörter sind nicht gleich.'
    return
  }

  busy.value = 'password'
  try {
    await changePassword(currentPassword.value, newPassword.value)
    passwordNotice.value = 'Ihr Passwort ist geändert. Sie bleiben hier angemeldet, auf allen anderen Geräten wurden Sie abgemeldet.'
    currentPassword.value = ''
    newPassword.value = ''
    confirmNewPassword.value = ''
  } catch (caught) {
    passwordError.value =
      caught instanceof ApiError ? caught.message : 'Die Anfrage ist fehlgeschlagen.'
  } finally {
    busy.value = null
  }
}

async function download(): Promise<void> {
  busy.value = 'export'
  error.value = null

  try {
    const data = await exportMyData()

    // Built and revoked here rather than linking to the endpoint: the export is a POST (it
    // writes an audit event), and a plain link would issue a GET.
    const url = URL.createObjectURL(
      new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }),
    )
    const link = document.createElement('a')
    link.href = url
    link.download = 'personal-data-export.json'
    link.click()
    URL.revokeObjectURL(url)

    notice.value = 'Ihre Daten sind heruntergeladen.'
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Der Export ist fehlgeschlagen.'
  } finally {
    busy.value = null
  }
}

async function signOutEverywhere(): Promise<void> {
  busy.value = 'sessions'
  try {
    const revoked = await auth.signOutEverywhere()
    notice.value =
      revoked === 1 ? 'Eine Sitzung wurde beendet.' : `${revoked} Sitzungen wurden beendet.`
    await router.push({ name: 'sign-in' })
  } finally {
    busy.value = null
  }
}

// --- Erneute Bestätigung (ADR-0052) ---------------------------------------------------------
//
// Das zweite Gerät abzuschalten und das Konto zu löschen fragt noch einmal nach dem Passwort und,
// wenn ein zweiter Faktor eingerichtet ist, nach einem Code. Beide Dialoge teilen sich die Felder;
// es ist immer nur einer offen, und jedes Öffnen und Schließen leert sie.

const reauthPassword = ref('')
const reauthCode = ref('')
const reauthError = ref<string | null>(null)
const eraseOpen = ref(false)
const disableOpen = ref(false)

function resetReauth(): void {
  reauthPassword.value = ''
  reauthCode.value = ''
  reauthError.value = null
}

watch([eraseOpen, disableOpen], resetReauth)

// A code is asked for exactly when a factor is enrolled. Switching it off always is one.
const reauthIncomplete = computed(
  () => reauthPassword.value === '' || (mfaEnrolled.value && reauthCode.value.length !== 6),
)

async function erase(): Promise<void> {
  busy.value = 'erase'
  reauthError.value = null

  try {
    await eraseMyAccount(reauthPassword.value, mfaEnrolled.value ? reauthCode.value : undefined)
    eraseOpen.value = false
    auth.onSessionLost()
    await router.push({ name: 'sign-in' })
  } catch (caught) {
    // Stays in the dialog: a wrong password is the commonest way to get here, and the person
    // should be able to try again without typing the confirmation word a second time.
    reauthError.value = caught instanceof ApiError ? caught.message : 'Die Anfrage ist fehlgeschlagen.'
  } finally {
    busy.value = null
  }
}

// --- Zwei-Faktor-Authentifizierung (ADR-0026) -----------------------------------------------

const roleLabels = computed(() =>
  (auth.user?.roles ?? []).map((role) =>
    role
      .replace(/^ROLE_/, '')
      .toLowerCase()
      .split('_')
      .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
      .join(' '),
  ),
)

const mfaEnrolled = computed(() => auth.user?.mfaEnrolled ?? false)
const mfaRequired = computed(() => auth.user?.mfaRequired ?? false)

const enrolOpen = ref(false)
const enrolment = ref<MfaEnrollment | null>(null)
const confirmCode = ref('')
const recoveryCodes = ref<string[] | null>(null)
const mfaError = ref<string | null>(null)
const mfaBusy = ref<string | null>(null)

function mfaMessage(caught: unknown): string {
  return caught instanceof ApiError ? caught.message : 'Die Anfrage ist fehlgeschlagen.'
}

async function startEnrol(): Promise<void> {
  mfaBusy.value = 'enrol'
  mfaError.value = null
  enrolment.value = null
  recoveryCodes.value = null
  confirmCode.value = ''
  enrolOpen.value = true

  try {
    enrolment.value = await enrolMfa()
  } catch (caught) {
    mfaError.value = mfaMessage(caught)
  } finally {
    mfaBusy.value = null
  }
}

async function submitConfirm(): Promise<void> {
  if (confirmCode.value.length !== 6) {
    mfaError.value = 'Geben Sie den sechsstelligen Code aus Ihrer Authenticator-App ein.'
    return
  }

  mfaBusy.value = 'confirm'
  mfaError.value = null

  try {
    const result = await confirmMfa(confirmCode.value)
    recoveryCodes.value = result.recoveryCodes
    enrolment.value = null
    confirmCode.value = ''
    // The factor is live; refresh /me so the screen reflects it without a manual reload.
    await auth.load()
  } catch (caught) {
    mfaError.value = mfaMessage(caught)
  } finally {
    mfaBusy.value = null
  }
}

function closeEnrol(): void {
  // A provisional secret left behind by an abandoned enrollment is harmless (it never becomes
  // live without a confirm), so the dialog can close at any step.
  enrolOpen.value = false
  enrolment.value = null
  recoveryCodes.value = null
  confirmCode.value = ''
  mfaError.value = null
}

async function copySecret(): Promise<void> {
  if (enrolment.value) {
    await copy(enrolment.value.secret, 'Schlüssel kopiert.', 'Sie können ihn im Dialog auch markieren.')
  }
}

async function copyRecoveryCodes(): Promise<void> {
  if (recoveryCodes.value) {
    await copy(
      recoveryCodes.value.join('\n'),
      'Wiederherstellungscodes kopiert.',
      'Sie können die Codes im Dialog auch markieren.',
    )
  }
}

async function confirmDisable(): Promise<void> {
  mfaBusy.value = 'disable'
  reauthError.value = null

  try {
    await disableMfa(reauthPassword.value, reauthCode.value)
    disableOpen.value = false
    await auth.load()
  } catch (caught) {
    reauthError.value = mfaMessage(caught)
  } finally {
    mfaBusy.value = null
  }
}
</script>

<template>
  <div class="mx-auto max-w-reading space-y-8">
    <section class="flex flex-wrap items-center gap-5 rounded-2xl border border-border bg-card p-6 shadow-card">
      <span
        class="grid size-16 shrink-0 place-items-center rounded-full bg-primary text-xl font-semibold text-primary-foreground"
        aria-hidden="true"
      >
        {{ auth.user?.username.slice(0, 2).toUpperCase() }}
      </span>
      <div class="min-w-0 flex-1">
        <h1 class="truncate text-2xl">{{ auth.user?.username }}</h1>
        <p class="text-sm text-muted-foreground">Ihr Konto</p>
      </div>
      <div class="flex flex-wrap gap-1.5">
        <Badge v-for="role in roleLabels" :key="role">{{ role }}</Badge>
        <Badge v-if="roleLabels.length === 0" variant="secondary">Keine Rolle</Badge>
      </div>
    </section>

    <p v-if="notice" class="rounded-lg bg-success/10 px-4 py-3 text-sm font-medium text-success" role="status">{{ notice }}</p>
    <p v-if="error" class="rounded-lg bg-destructive/10 px-4 py-3 text-sm font-medium text-destructive" role="alert">{{ error }}</p>

    <section class="grid gap-4 md:grid-cols-[15rem_1fr] md:gap-8">
      <div>
        <h2 class="text-base font-semibold">Zwei-Faktor-Anmeldung</h2>
        <p class="mt-1 text-sm text-muted-foreground">Ein Code aus Ihrer Authenticator-App schützt die Anmeldung zusätzlich.</p>
      </div>
      <div class="flex flex-wrap items-center gap-4 rounded-2xl border border-border bg-card p-5 shadow-card">
        <span
          :class="
            cn(
              'grid size-11 shrink-0 place-items-center rounded-xl',
              mfaEnrolled ? 'bg-success/12 text-success' : 'bg-warning/12 text-warning',
            )
          "
        >
          <ShieldCheck class="size-5" />
        </span>
        <div class="min-w-48 flex-1">
          <p class="font-semibold">{{ mfaEnrolled ? 'Aktiviert' : 'Nicht aktiviert' }}</p>
          <p class="text-sm text-muted-foreground">
            {{ mfaEnrolled ? 'Bei jeder Anmeldung fragen wir nach einem Code.' : 'Ihr Konto ist nur durch das Passwort geschützt.' }}
          </p>
        </div>
        <Badge v-if="mfaRequired" variant="warning">Pflicht</Badge>
        <Button v-if="!mfaEnrolled" :disabled="busy !== null" @click="startEnrol">Einrichten</Button>
        <Button v-else variant="outline" :disabled="busy !== null" @click="disableOpen = true">Deaktivieren</Button>
        <p v-if="mfaRequired && !mfaEnrolled" class="w-full rounded-lg bg-warning/10 px-3.5 py-2.5 text-sm font-medium text-warning">
          Ihre Administration verlangt die Zwei-Faktor-Anmeldung. Richten Sie sie ein, damit Sie sich weiter anmelden können.
        </p>
      </div>
    </section>

    <section class="grid gap-4 md:grid-cols-[15rem_1fr] md:gap-8">
      <div>
        <h2 class="text-base font-semibold">Passwort ändern</h2>
        <p class="mt-1 text-sm text-muted-foreground">Danach sind Sie nur noch auf diesem Gerät angemeldet.</p>
      </div>
      <form
        class="space-y-4 rounded-2xl border border-border bg-card p-5 shadow-card"
        novalidate
        @submit.prevent="submitChangePassword"
      >
        <p v-if="passwordNotice" class="rounded-lg bg-success/10 px-3.5 py-2.5 text-sm font-medium text-success" role="status">
          {{ passwordNotice }}
        </p>
        <p v-if="passwordError" class="rounded-lg bg-destructive/10 px-3.5 py-2.5 text-sm font-medium text-destructive" role="alert">
          {{ passwordError }}
        </p>
        <FormField
          id="current-password"
          v-model="currentPassword"
          label="Aktuelles Passwort"
          type="password"
          autocomplete="current-password"
        />
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField
            id="new-password"
            v-model="newPassword"
            label="Neues Passwort"
            type="password"
            autocomplete="new-password"
          />
          <FormField
            id="confirm-new-password"
            v-model="confirmNewPassword"
            label="Neues Passwort wiederholen"
            type="password"
            autocomplete="new-password"
            :error="newPasswordMismatch ? 'Die beiden neuen Passwörter sind nicht gleich.' : undefined"
          />
        </div>
        <div class="flex justify-end">
          <Button type="submit" :disabled="busy !== null || !canChangePassword">
            {{ busy === 'password' ? 'Bitte warten…' : 'Passwort ändern' }}
          </Button>
        </div>
      </form>
    </section>

    <section class="grid gap-4 md:grid-cols-[15rem_1fr] md:gap-8">
      <div>
        <h2 class="text-base font-semibold">Sitzungen</h2>
        <p class="mt-1 text-sm text-muted-foreground">Wo Sie gerade angemeldet sind.</p>
      </div>
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-card p-5 shadow-card">
        <Button as-child variant="outline">
          <RouterLink :to="{ name: 'sessions' }"><MonitorSmartphone /> Aktive Sitzungen ansehen</RouterLink>
        </Button>
        <div class="flex items-center gap-1.5">
          <Button variant="outline" :disabled="busy !== null" @click="signOutEverywhere">
            <LogOut /> Überall abmelden
          </Button>
          <InfoTip>Beendet alle Ihre Sitzungen, auch diese hier. Danach melden Sie sich neu an.</InfoTip>
        </div>
      </div>
    </section>

    <section class="grid gap-4 md:grid-cols-[15rem_1fr] md:gap-8">
      <div>
        <h2 class="text-base font-semibold">Ihre Daten</h2>
        <p class="mt-1 text-sm text-muted-foreground">Eine Kopie zum Mitnehmen.</p>
      </div>
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-card p-5 shadow-card">
        <div class="flex items-center gap-1.5 text-sm text-muted-foreground">
          Alle Daten zu Ihrem Konto als JSON-Datei.
          <InfoTip>Das ist Ihr Recht auf Datenübertragbarkeit nach Art. 20 DSGVO.</InfoTip>
        </div>
        <Button variant="outline" :disabled="busy !== null" @click="download">
          <Download /> {{ busy === 'export' ? 'Wird vorbereitet…' : 'Daten herunterladen' }}
        </Button>
      </div>
    </section>

    <section class="grid gap-4 md:grid-cols-[15rem_1fr] md:gap-8">
      <div>
        <h2 class="text-base font-semibold text-destructive">Konto löschen</h2>
        <p class="mt-1 text-sm text-muted-foreground">Lässt sich nicht rückgängig machen.</p>
      </div>
      <!--
        A typed confirmation rather than a confirm() dialog. Modal dialogs get dismissed by
        reflex; typing the word is a deliberate act, and it cannot be triggered by a stray
        Enter key on a focused button.
      -->
      <div class="space-y-4 rounded-2xl border border-destructive/50 bg-card p-5 shadow-card">
        <div class="flex items-start gap-1.5 text-sm">
          <p>Ihr Konto wird anonymisiert und alle Sitzungen enden.</p>
          <InfoTip class="-my-0.5">
            Sicherheitsrelevante Einträge bleiben wie vorgeschrieben erhalten. Sie lassen sich Ihnen
            danach aber nicht mehr zuordnen.
          </InfoTip>
        </div>
        <div class="flex flex-wrap items-end gap-3">
          <div class="min-w-56 flex-1 space-y-1.5">
            <Label for="confirm-erase">
              Zur Bestätigung <code class="font-mono font-semibold">LÖSCHEN</code> eingeben
            </Label>
            <Input id="confirm-erase" v-model="confirmErase" autocomplete="off" />
          </div>
          <Button variant="destructive" :disabled="confirmErase !== 'LÖSCHEN' || busy !== null" @click="eraseOpen = true">
            Mein Konto löschen
          </Button>
        </div>
      </div>
    </section>

    <!--
      Enrollment (ADR-0026): a provisional secret is provisioned, the user scans the QR with an
      authenticator, proves it with a current code, and the server mints the one-time recovery
      codes. The secret is never live until the confirm step, so closing the dialog early leaves
      no factor behind.
    -->
    <Dialog :open="enrolOpen" @update:open="(o: boolean) => !o && closeEnrol()">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Zwei-Faktor-Anmeldung einrichten</DialogTitle>
          <DialogDescription>
            Scannen Sie den QR-Code mit Ihrer Authenticator-App oder tippen Sie den Schlüssel ab.
          </DialogDescription>
        </DialogHeader>

        <div v-if="mfaError" class="rounded-lg bg-destructive/10 px-3.5 py-2.5 text-sm font-medium text-destructive" role="alert">
          {{ mfaError }}
        </div>

        <!-- Step 1: scan, then confirm with a live code. -->
        <div v-if="recoveryCodes === null" class="space-y-4">
          <div v-if="enrolment" class="space-y-4">
            <div class="flex justify-center rounded-xl bg-white p-3">
              <img :src="enrolment.qrDataUrl" alt="QR-Code für die Authenticator-App" class="size-48" />
            </div>
            <div class="space-y-1.5">
              <div class="flex items-center justify-between">
                <span class="flex items-center gap-1 text-sm font-medium">
                  Schlüssel
                  <InfoTip class="-my-1">Falls Ihre App den QR-Code nicht lesen kann, geben Sie diesen Schlüssel von Hand ein.</InfoTip>
                </span>
                <Button variant="ghost" size="sm" @click="copySecret">Kopieren</Button>
              </div>
              <code class="block break-all rounded-lg border border-border bg-background px-3.5 py-2.5 font-mono text-sm">{{ enrolment.secret }}</code>
            </div>
            <div class="space-y-1.5">
              <label for="mfa-confirm" class="text-sm font-medium">Code aus der App</label>
              <OtpInput id="mfa-confirm" v-model="confirmCode" />
            </div>
            <Button class="w-full" :disabled="mfaBusy !== null" @click="submitConfirm">
              {{ mfaBusy === 'confirm' ? 'Bitte warten…' : 'Bestätigen' }}
            </Button>
          </div>
          <div v-else class="text-sm text-muted-foreground">Einen Moment, der Schlüssel wird erzeugt…</div>
        </div>

        <!-- Step 2: the recovery codes, shown exactly once. -->
        <div v-else class="space-y-3">
          <p class="rounded-lg bg-warning/10 px-3.5 py-2.5 text-sm font-medium text-warning">
            Speichern Sie diese Codes sicher. Sie sehen sie nur jetzt.
          </p>
          <code class="grid grid-cols-2 gap-1 rounded-lg border border-border bg-background px-3.5 py-3 font-mono text-sm">
            <div v-for="code in recoveryCodes" :key="code">{{ code }}</div>
          </code>
          <Button variant="outline" class="w-full" @click="copyRecoveryCodes">Codes kopieren</Button>
        </div>

        <DialogFooter>
          <Button variant="outline" :disabled="mfaBusy !== null" @click="closeEnrol">
            {{ recoveryCodes === null ? 'Abbrechen' : 'Fertig' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      v-model:open="disableOpen"
      title="Zwei-Faktor-Anmeldung ausschalten?"
      description="Danach reicht wieder Ihr Passwort. Verlangt Ihre Administration den zweiten Faktor, gilt das weiterhin. Dann können Sie sich ohne ihn nicht mehr anmelden."
      confirm-label="Ausschalten"
      :confirm-disabled="reauthIncomplete"
      :busy="mfaBusy !== null"
      @confirm="confirmDisable"
    >
      <ReauthenticationFields
        v-model:password="reauthPassword"
        v-model:code="reauthCode"
        :with-code="true"
        :error="reauthError"
      />
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="eraseOpen"
      title="Konto endgültig löschen?"
      description="Ihr Konto wird anonymisiert und alle Sitzungen enden. Das lässt sich nicht rückgängig machen."
      confirm-label="Konto löschen"
      :confirm-disabled="reauthIncomplete"
      :busy="busy === 'erase'"
      @confirm="erase"
    >
      <ReauthenticationFields
        v-model:password="reauthPassword"
        v-model:code="reauthCode"
        :with-code="mfaEnrolled"
        :error="reauthError"
      />
    </ConfirmDialog>
  </div>
</template>
