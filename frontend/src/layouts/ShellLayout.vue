<script setup lang="ts">
import AppSidebar from '@/components/app/AppSidebar.vue'
import AppTopbar from '@/components/app/AppTopbar.vue'
import { cn } from '@/lib/utils'
import { useUiStore } from '@/stores/ui'

const ui = useUiStore()
</script>

<template>
  <div class="min-h-dvh bg-background">
    <AppSidebar />
    <div
      :class="cn('flex min-h-dvh flex-col transition-[padding]', ui.sidebarCollapsed ? 'md:pl-[4.5rem]' : 'md:pl-64')"
    >
      <AppTopbar />
      <main class="mx-auto w-full max-w-page flex-1 px-4 py-6 md:px-8 md:py-8 2xl:px-12">
        <RouterView />
      </main>
    </div>
  </div>
</template>
