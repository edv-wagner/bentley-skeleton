<script setup lang="ts">
import { X } from 'lucide-vue-next'

import AppUserMenu from '@/components/app/AppUserMenu.vue'
import { Button } from '@/components/ui/button'
import { useNavigation } from '@/composables/useNavigation'
import { cn } from '@/lib/utils'
import { useUiStore } from '@/stores/ui'

const ui = useUiStore()
const sections = useNavigation()
</script>

<template>
  <!-- Overlay backdrop, small screens only. -->
  <div
    v-if="ui.sidebarOpen"
    class="fixed inset-0 z-30 bg-black/50 md:hidden"
    @click="ui.sidebarOpen = false"
  />

  <!-- Ink in both themes (ADR-0046). The colours come from the --sidebar-* tokens. -->
  <aside
    :class="
      cn(
        'fixed inset-y-0 left-0 z-40 flex flex-col bg-sidebar text-sidebar-foreground transition-[width,transform] duration-200',
        ui.sidebarCollapsed ? 'w-[4.5rem]' : 'w-64',
        ui.sidebarOpen ? 'translate-x-0' : '-translate-x-full md:translate-x-0',
      )
    "
  >
    <div class="flex h-16 shrink-0 items-center gap-2 px-4">
      <RouterLink
        :to="{ name: 'admin' }"
        class="flex min-w-0 items-center gap-2.5 rounded-lg text-sidebar-accent-foreground"
      >
        <span
          class="grid size-8 shrink-0 place-items-center rounded-[0.5625rem] bg-sidebar-brand text-[0.9375rem] font-bold text-white"
          aria-hidden="true"
        >
          b
        </span>
        <span v-if="!ui.sidebarCollapsed" class="text-base font-semibold tracking-tight">bentley</span>
        <span
          v-if="!ui.sidebarCollapsed"
          class="rounded-full bg-sidebar-brand/25 px-2 py-0.5 text-[0.6875rem] font-medium text-sidebar-accent-foreground"
        >
          Admin
        </span>
      </RouterLink>
      <Button
        variant="ghost"
        size="icon"
        class="ml-auto text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground md:hidden"
        aria-label="Navigation schließen"
        @click="ui.sidebarOpen = false"
      >
        <X />
      </Button>
    </div>

    <nav aria-label="Hauptnavigation" class="flex-1 space-y-6 overflow-y-auto px-3 py-4">
      <div v-for="section in sections" :key="section.label">
        <p
          v-if="!ui.sidebarCollapsed"
          class="px-3 pb-1.5 text-[0.6875rem] font-medium uppercase tracking-wider text-sidebar-muted"
        >
          {{ section.label }}
        </p>
        <ul class="space-y-0.5">
          <li v-for="item in section.items" :key="item.to">
            <!--
              RouterLink's active-class matches by prefix, so `/admin` would light up on
              `/admin/users` too. The slot gives both flags, and `exact` picks one.
            -->
            <RouterLink v-slot="{ href, navigate, isActive, isExactActive }" :to="item.to" custom>
              <a
                :href="href"
                :title="ui.sidebarCollapsed ? item.label : undefined"
                :aria-current="(item.exact ? isExactActive : isActive) ? 'page' : undefined"
                :class="
                  cn(
                    'flex h-10 items-center gap-3 rounded-lg px-3 text-sm font-normal no-underline transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                    (item.exact ? isExactActive : isActive)
                      ? 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'
                      : 'text-sidebar-foreground',
                  )
                "
                @click="
                  (event: MouseEvent) => {
                    ui.sidebarOpen = false
                    navigate(event)
                  }
                "
              >
                <component :is="item.icon" class="size-[1.125rem] shrink-0" />
                <span v-if="!ui.sidebarCollapsed" class="flex-1 truncate">{{ item.label }}</span>
                <span
                  v-if="!ui.sidebarCollapsed && (item.exact ? isExactActive : isActive)"
                  class="size-1.5 rounded-full bg-primary"
                  aria-hidden="true"
                />
              </a>
            </RouterLink>
          </li>
        </ul>
      </div>
    </nav>

    <div class="shrink-0 p-3">
      <AppUserMenu :compact="ui.sidebarCollapsed" />
    </div>
  </aside>
</template>
