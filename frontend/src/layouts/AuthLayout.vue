<script setup lang="ts">
import AppThemeToggle from '@/components/app/AppThemeToggle.vue'

/**
 * Sign-in and second factor: the form on the left, an ink panel on the right that says what this
 * application is about. The panel is decoration and hides on small screens, where it would only
 * push the form down.
 */
const requests = [
  { method: 'GET', path: '/admin/users', verdict: 'user.read', allowed: true, indent: '' },
  { method: 'PATCH', path: '/admin/roles/editor', verdict: 'role.update', allowed: true, indent: 'ml-7' },
  { method: 'DELETE', path: '/admin/users/…9f2c', verdict: '403', allowed: false, indent: 'ml-14' },
]
</script>

<template>
  <div class="grid min-h-dvh bg-background lg:grid-cols-2">
    <div class="flex flex-col px-6 py-5 md:px-10">
      <header class="flex items-center justify-between">
        <RouterLink to="/" class="flex items-center gap-2.5 font-semibold tracking-tight">
          <span
            class="grid size-8 place-items-center rounded-[0.5625rem] bg-sidebar-brand text-[0.9375rem] font-bold text-white"
            aria-hidden="true"
          >
            b
          </span>
          <span class="text-base">bentley</span>
        </RouterLink>
        <AppThemeToggle />
      </header>

      <main class="flex flex-1 items-center justify-center py-12">
        <div class="w-full max-w-sm">
          <RouterView />
        </div>
      </main>
    </div>

    <aside
      class="hidden flex-col justify-between gap-12 bg-sidebar p-12 text-sidebar-accent-foreground lg:flex"
    >
      <p class="text-xs font-medium uppercase tracking-wider text-sidebar-muted">
        Zugriff, nachvollziehbar
      </p>

      <!-- An illustration of what the API does on every request: check, then allow or refuse. -->
      <div class="mx-auto flex w-full max-w-md flex-col gap-3" aria-hidden="true">
        <div
          v-for="request in requests"
          :key="request.method"
          :class="[
            'flex items-center gap-3 rounded-2xl border px-4 py-3.5',
            request.allowed ? 'border-sidebar-border bg-white/[0.03]' : 'border-[#3a1f2a] bg-[#1a1420]',
            request.indent,
          ]"
        >
          <code class="w-14 font-mono text-xs text-sidebar-muted">{{ request.method }}</code>
          <code class="flex-1 truncate font-mono text-[0.8125rem]">{{ request.path }}</code>
          <span
            :class="[
              'rounded-full px-2.5 py-0.5 text-xs font-semibold',
              request.allowed ? 'bg-[#0f2a1f] text-[#4fd99b]' : 'bg-[#341820] text-[#ff9aa6]',
            ]"
          >
            {{ request.verdict }}{{ request.allowed ? ' ✓' : '' }}
          </span>
        </div>
      </div>

      <blockquote class="max-w-lg space-y-2.5">
        <p class="text-[1.375rem] leading-snug tracking-tight">
          Eine headless Symfony-API mit objektbezogener ACL. Die Architektur wird durch Werkzeuge
          erzwungen, nicht durch Konvention.
        </p>
        <footer class="text-sm text-sidebar-muted">bentley-skeleton</footer>
      </blockquote>
    </aside>
  </div>
</template>
