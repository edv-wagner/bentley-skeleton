<script setup lang="ts">
import { CornerDownLeft, MonitorSmartphone, SunMoon, User as UserIcon, type LucideIcon } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogTitle,
} from '@/components/ui/dialog'
import { useNavigation } from '@/composables/useNavigation'
import { useTheme } from '@/composables/useTheme'
import { cn } from '@/lib/utils'

/**
 * Jump anywhere with Ctrl/Cmd+K.
 *
 * The entries come from the same navigation the sidebar renders, so a screen the caller may not
 * open is not offered here either. Filtering a fixed menu in the browser is fine; this is not a
 * list of server data.
 */
const open = defineModel<boolean>('open', { required: true })

const router = useRouter()
const sections = useNavigation()
const { toggle } = useTheme()

interface Entry {
  label: string
  group: string
  icon: LucideIcon
  run: () => void
}

const query = ref('')
const active = ref(0)

const entries = computed<Entry[]>(() => [
  ...sections.value.flatMap((section) =>
    section.items.map((item) => ({
      label: item.label,
      group: 'Springen zu',
      icon: item.icon,
      run: () => void router.push(item.to),
    })),
  ),
  { label: 'Ihr Konto', group: 'Springen zu', icon: UserIcon, run: () => void router.push('/account') },
  {
    label: 'Aktive Sitzungen',
    group: 'Springen zu',
    icon: MonitorSmartphone,
    run: () => void router.push('/account/sessions'),
  },
  { label: 'Hell oder dunkel umschalten', group: 'Aktionen', icon: SunMoon, run: toggle },
])

const matches = computed(() => {
  const needle = query.value.trim().toLowerCase()
  return needle === '' ? entries.value : entries.value.filter((e) => e.label.toLowerCase().includes(needle))
})

watch(open, (isOpen) => {
  if (isOpen) {
    query.value = ''
    active.value = 0
  }
})

watch(query, () => {
  active.value = 0
})

function choose(entry: Entry | undefined): void {
  if (!entry) return
  open.value = false
  entry.run()
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    active.value = Math.min(active.value + 1, matches.value.length - 1)
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    active.value = Math.max(active.value - 1, 0)
  } else if (event.key === 'Enter') {
    event.preventDefault()
    choose(matches.value[active.value])
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="top-28 max-w-xl translate-y-0 gap-0 overflow-hidden p-0">
      <DialogTitle class="sr-only">Schnellzugriff</DialogTitle>
      <DialogDescription class="sr-only">
        Tippen Sie, um eine Seite oder Aktion zu finden. Mit den Pfeiltasten wählen, mit Enter öffnen.
      </DialogDescription>

      <input
        v-model="query"
        type="text"
        placeholder="Wohin möchten Sie?"
        aria-label="Seite oder Aktion suchen"
        autocomplete="off"
        class="h-14 w-full border-b border-border bg-transparent px-5 text-base outline-none placeholder:text-muted-foreground"
        @keydown="onKeydown"
      />

      <ul class="max-h-80 overflow-y-auto p-2" aria-label="Treffer">
        <li v-for="(entry, index) in matches" :key="entry.label">
          <p
            v-if="index === 0 || matches[index - 1].group !== entry.group"
            class="px-3 pb-1 pt-2 text-[0.6875rem] font-medium uppercase tracking-wider text-muted-foreground"
          >
            {{ entry.group }}
          </p>
          <button
            type="button"
            :class="
              cn(
                'flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm',
                index === active ? 'bg-accent text-accent-foreground' : 'hover:bg-accent/60',
              )
            "
            @mouseenter="active = index"
            @click="choose(entry)"
          >
            <component :is="entry.icon" class="size-4 text-muted-foreground" />
            <span class="flex-1">{{ entry.label }}</span>
            <CornerDownLeft v-if="index === active" class="size-3.5 text-muted-foreground" />
          </button>
        </li>
        <li v-if="matches.length === 0" class="px-3 py-6 text-center text-sm text-muted-foreground">
          Nichts gefunden.
        </li>
      </ul>
    </DialogContent>
  </Dialog>
</template>
