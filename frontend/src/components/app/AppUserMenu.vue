<script setup lang="ts">
import { ChevronsUpDown, LogOut, MonitorSmartphone, User as UserIcon } from 'lucide-vue-next'
import { computed } from 'vue'
import { useRouter } from 'vue-router'

import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { useToast } from '@/composables/useToast'
import { cn } from '@/lib/utils'
import { useAuthStore } from '@/stores/auth'

/** The account card at the foot of the sidebar. `compact` is the collapsed sidebar: avatar only. */
const props = defineProps<{ compact?: boolean }>()

const auth = useAuthStore()
const router = useRouter()
const toast = useToast()

const username = computed(() => auth.user?.username ?? '')
const initials = computed(() => username.value.slice(0, 2).toUpperCase())

/** `ROLE_SUPPORT_LEAD` reads as "Support Lead": the role is shown, not parsed. */
const roleLabel = computed(() => {
  const role = auth.user?.roles[0]
  if (!role) return 'Ohne Rolle'

  return role
    .replace(/^ROLE_/, '')
    .toLowerCase()
    .split('_')
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ')
})

async function signOut(): Promise<void> {
  try {
    await auth.signOut()
  } catch {
    // signOut() clears local state in a finally, so the user is signed out either way.
    toast.info('Lokal abgemeldet', 'Der Server war nicht erreichbar.')
  }

  await router.push({ name: 'sign-in' })
}
</script>

<template>
  <DropdownMenu>
    <DropdownMenuTrigger
      aria-label="Kontomenü"
      :class="
        cn(
          'flex w-full cursor-pointer items-center gap-2.5 rounded-xl border border-sidebar-border bg-white/[0.03] p-2 text-left transition-colors hover:bg-sidebar-accent',
          props.compact && 'justify-center border-transparent bg-transparent p-1.5',
        )
      "
    >
      <span
        class="grid size-9 shrink-0 place-items-center rounded-full bg-sidebar-brand/30 text-xs font-semibold text-sidebar-accent-foreground"
        aria-hidden="true"
      >
        {{ initials }}
      </span>
      <span v-if="!props.compact" class="flex min-w-0 flex-1 flex-col">
        <span class="truncate text-sm font-medium text-sidebar-accent-foreground">{{ username }}</span>
        <span class="truncate text-xs text-sidebar-muted">{{ roleLabel }}</span>
      </span>
      <ChevronsUpDown v-if="!props.compact" class="size-4 shrink-0 text-sidebar-muted" />
    </DropdownMenuTrigger>

    <DropdownMenuContent side="top" align="start" class="w-60">
      <DropdownMenuLabel class="truncate font-normal text-muted-foreground">
        Angemeldet als <span class="font-medium text-foreground">{{ username }}</span>
      </DropdownMenuLabel>
      <DropdownMenuSeparator />
      <DropdownMenuItem as-child>
        <RouterLink to="/account"><UserIcon /> Ihr Konto</RouterLink>
      </DropdownMenuItem>
      <DropdownMenuItem as-child>
        <RouterLink to="/account/sessions"><MonitorSmartphone /> Aktive Sitzungen</RouterLink>
      </DropdownMenuItem>
      <DropdownMenuSeparator />
      <!-- Exactly "Abmelden": e2e/sign-in.spec.ts matches this label with { exact: true } to
           tell it apart from "Überall abmelden" on the account page. -->
      <DropdownMenuItem @select="signOut"><LogOut /> Abmelden</DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
