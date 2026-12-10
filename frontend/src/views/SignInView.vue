<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import AppForm from '@/components/AppForm.vue'
import FormField from '@/components/FormField.vue'
import { ApiError } from '@/api/problem'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()

const username = ref('')
const password = ref('')
const busy = ref(false)
const error = ref<ApiError | Error | null>(null)

async function submit(): Promise<void> {
  busy.value = true
  error.value = null

  try {
    await auth.signIn(username.value, password.value)

    // A pending second factor is owed: off to the verify screen, not the account page. The
    // guard would catch this on the next navigation, but routing directly avoids a flash. The
    // original destination rides along as a query so the verify screen can honor it on success.
    if (auth.mfaPending) {
      const redirect = route.query.redirect
      await router.push({
        name: 'mfa',
        query: typeof redirect === 'string' ? { redirect } : undefined,
      })
      return
    }

    // Back to wherever the guard interrupted, or the account page.
    const redirect = route.query.redirect
    await router.push(typeof redirect === 'string' ? redirect : { name: 'account' })
  } catch (caught) {
    error.value = caught as ApiError
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AppForm
    title="Anmelden"
    subtitle="Willkommen zurück. Melden Sie sich mit Ihrem Konto an."
    submit-label="Anmelden"
    :busy="busy"
    :error="error"
    @submit="submit"
  >
    <FormField
      id="username"
      v-model="username"
      label="Benutzername"
      type="text"
      autocomplete="username"
    />
    <FormField
      id="password"
      v-model="password"
      label="Passwort"
      type="password"
      autocomplete="current-password"
    />

    <template #footer>
      <p class="text-center text-sm text-muted-foreground">
        Passwort vergessen? Ihre Administration kann es zurücksetzen.
      </p>
    </template>
  </AppForm>
</template>