<script setup lang="ts">
import { ShieldAlert } from 'lucide-vue-next'

import InfoTip from '@/components/InfoTip.vue'
import { Button } from '@/components/ui/button'
</script>

<template>
  <div class="flex flex-col items-center gap-3 py-20 text-center">
    <span class="mb-2 grid size-14 place-items-center rounded-2xl bg-muted text-muted-foreground">
      <ShieldAlert class="size-7" />
    </span>
    <div class="flex items-center gap-1.5">
      <h1 class="text-2xl font-semibold">Kein Zugriff</h1>
      <InfoTip side="bottom">
        Ihre Administration kann Ihnen die Berechtigung geben. Sie gilt dann sofort, ohne neue
        Anmeldung.
      </InfoTip>
    </div>
    <p class="max-w-md text-sm text-muted-foreground">
      Für diese Seite fehlt Ihrem Konto eine Berechtigung.
    </p>
    <Button as-child variant="outline" class="mt-2">
      <RouterLink to="/admin">Zurück zur Administration</RouterLink>
    </Button>
  </div>
</template>
