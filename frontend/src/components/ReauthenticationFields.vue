<script setup lang="ts">
import FormField from '@/components/FormField.vue'
import InfoTip from '@/components/InfoTip.vue'
import OtpInput from '@/components/OtpInput.vue'

/**
 * The fields of a re-authentication: the current password and, when a second factor is enrolled,
 * a code from the authenticator app (ADR-0052).
 *
 * Asked before the changes a stolen session must not be able to make on its own: turning the
 * second factor off, and erasing the account. The explanations sit behind the "i" (ADR-0046).
 */
const password = defineModel<string>('password', { required: true })
const code = defineModel<string>('code', { required: true })

defineProps<{
  /** Whether a second factor is enrolled, and so a code is asked for. */
  withCode: boolean
  error?: string | null
}>()
</script>

<template>
  <div class="space-y-4">
    <p v-if="error" class="rounded-lg bg-destructive/10 px-3.5 py-2.5 text-sm font-medium text-destructive" role="alert">
      {{ error }}
    </p>
    <FormField
      id="reauth-password"
      v-model="password"
      label="Aktuelles Passwort"
      type="password"
      autocomplete="current-password"
      hint="Wir fragen noch einmal nach, damit niemand Ihr Konto ändert, der nur Ihren geöffneten Browser vorfindet."
    />
    <div v-if="withCode" class="space-y-1.5">
      <div class="flex items-center gap-1">
        <label for="reauth-code" class="text-sm font-medium">Code aus der App</label>
        <InfoTip class="-my-1">
          Der sechsstellige Code, den Ihre Authenticator-App jetzt anzeigt. Ein Code gilt nur einmal.
          Haben Sie ihn gerade zur Anmeldung benutzt, warten Sie auf den nächsten.
        </InfoTip>
      </div>
      <OtpInput id="reauth-code" v-model="code" />
    </div>
  </div>
</template>
