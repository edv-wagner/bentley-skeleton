<script setup lang="ts">
import { Inbox } from 'lucide-vue-next'

defineProps<{ title: string; description?: string }>()
</script>

<template>
  <div class="flex flex-col items-center gap-2 px-6 py-14 text-center">
    <span class="mb-1 grid size-11 place-items-center rounded-xl bg-muted text-muted-foreground">
      <Inbox class="size-5" />
    </span>
    <p class="font-semibold">{{ title }}</p>
    <p v-if="description" class="max-w-sm text-sm text-muted-foreground">{{ description }}</p>
    <slot />
  </div>
</template>
