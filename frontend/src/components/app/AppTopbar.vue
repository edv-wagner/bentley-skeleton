<script setup lang="ts">
import { useEventListener } from '@vueuse/core'
import { Menu, PanelLeft, Search } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'

import AppThemeToggle from '@/components/app/AppThemeToggle.vue'
import CommandPalette from '@/components/app/CommandPalette.vue'
import { Button } from '@/components/ui/button'
import { useUiStore } from '@/stores/ui'

const ui = useUiStore()
const route = useRoute()

/** Breadcrumb trail from route meta, so a screen names itself in one place. */
const crumbs = computed<string[]>(() => {
  const trail = route.meta.breadcrumb
  if (Array.isArray(trail)) {
    return trail.filter((part): part is string => typeof part === 'string')
  }

  return typeof route.meta.title === 'string' ? [route.meta.title] : []
})

const paletteOpen = ref(false)

/** The shortcut people already know from other tools. On a Mac it is Cmd, elsewhere Ctrl. */
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform)
const shortcut = isMac ? '⌘K' : 'Strg K'

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    paletteOpen.value = !paletteOpen.value
  }
})
</script>

<template>
  <header
    class="sticky top-0 z-20 flex h-16 shrink-0 items-center gap-2 border-b border-border bg-card/85 px-4 backdrop-blur md:px-8"
  >
    <Button
      variant="ghost"
      size="icon"
      class="-ml-2 md:hidden"
      aria-label="Navigation öffnen"
      @click="ui.sidebarOpen = true"
    >
      <Menu />
    </Button>
    <Button
      variant="ghost"
      size="icon"
      class="-ml-3 hidden text-muted-foreground md:inline-flex"
      aria-label="Seitenleiste ein- oder ausklappen"
      @click="ui.toggleSidebar()"
    >
      <PanelLeft />
    </Button>

    <nav aria-label="Navigationspfad" class="min-w-0">
      <ol class="flex items-center gap-1.5 text-sm">
        <li v-for="(crumb, index) in crumbs" :key="crumb" class="flex min-w-0 items-center gap-1.5">
          <span v-if="index > 0" class="text-muted-foreground/60" aria-hidden="true">/</span>
          <span
            :class="index === crumbs.length - 1 ? 'truncate font-medium' : 'truncate text-muted-foreground'"
          >
            {{ crumb }}
          </span>
        </li>
      </ol>
    </nav>

    <div class="ml-auto flex items-center gap-2">
      <button
        type="button"
        class="hidden h-10 w-72 cursor-pointer items-center gap-2.5 rounded-lg border border-border bg-background px-3 text-sm text-muted-foreground transition-colors hover:bg-accent sm:flex"
        @click="paletteOpen = true"
      >
        <Search class="size-4" />
        <span class="flex-1 text-left">Suchen oder springen…</span>
        <kbd class="rounded-md border border-border bg-card px-1.5 py-0.5 font-mono text-[0.6875rem]">
          {{ shortcut }}
        </kbd>
      </button>
      <Button
        variant="outline"
        size="icon"
        class="sm:hidden"
        aria-label="Suchen oder springen"
        @click="paletteOpen = true"
      >
        <Search />
      </Button>
      <AppThemeToggle />
    </div>

    <CommandPalette v-model:open="paletteOpen" />
  </header>
</template>
