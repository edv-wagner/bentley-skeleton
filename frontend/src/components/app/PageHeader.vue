<script setup lang="ts">
import InfoTip from '@/components/InfoTip.vue'

/**
 * The top of every shell screen: a title, an optional help text behind an "i", and the
 * screen's main actions on the right.
 *
 * The default slot is for one short line under the title, not for an explanation. An
 * explanation goes into the `info` slot (ADR-0046).
 */
defineProps<{
  title: string
  /** A small line above the title, such as today's date. */
  eyebrow?: string
}>()
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-4">
    <div class="min-w-0 space-y-1">
      <p v-if="eyebrow" class="text-sm text-muted-foreground">{{ eyebrow }}</p>
      <div class="flex items-center gap-2">
        <h1 class="truncate text-3xl font-semibold tracking-tight">{{ title }}</h1>
        <InfoTip v-if="$slots.info" side="bottom" class="mt-1">
          <slot name="info" />
        </InfoTip>
      </div>
      <p v-if="$slots.default" class="text-sm text-muted-foreground">
        <slot />
      </p>
    </div>
    <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
      <slot name="actions" />
    </div>
  </div>
</template>
