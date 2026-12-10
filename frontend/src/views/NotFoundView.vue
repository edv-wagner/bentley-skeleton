<script setup lang="ts">
import { Compass } from 'lucide-vue-next'

import { Button } from '@/components/ui/button'
</script>

<template>
  <main class="grid min-h-dvh place-items-center bg-background px-6">
    <section class="flex flex-col items-center gap-3 text-center">
      <span class="mb-2 grid size-14 place-items-center rounded-2xl bg-primary/12 text-primary">
        <Compass class="size-7" />
      </span>
      <p class="font-mono text-sm text-muted-foreground">404</p>
      <h1>Seite nicht gefunden</h1>
      <p class="max-w-sm text-sm text-muted-foreground">Unter dieser Adresse gibt es nichts.</p>
      <Button as-child class="mt-3">
        <RouterLink :to="{ name: 'sign-in' }">Zur Startseite</RouterLink>
      </Button>
    </section>
  </main>
</template>
