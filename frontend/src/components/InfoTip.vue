<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui'
import type { HTMLAttributes } from 'vue'

import { cn } from '@/lib/utils'

/**
 * A small "i" that opens a help text (ADR-0046).
 *
 * Explanations live here instead of as paragraphs on the page, so a screen shows its data first
 * and its reasoning on request. It is a popover, not a tooltip: a tooltip does not open on a tap,
 * and a help text a phone user cannot reach is no help text.
 *
 * The label is deliberately generic. A label such as "Hinweis zu Passwort" would also match every
 * `getByLabel('Passwort')` in the e2e suite and in assistive technology's form navigation.
 */
const props = withDefaults(
  defineProps<{
    label?: string
    side?: 'top' | 'right' | 'bottom' | 'left'
    class?: HTMLAttributes['class']
  }>(),
  { label: 'Hinweis anzeigen', side: 'top', class: undefined },
)
</script>

<template>
  <PopoverRoot>
    <PopoverTrigger
      type="button"
      :aria-label="props.label"
      :class="
        cn(
          'inline-grid size-6 shrink-0 cursor-pointer place-items-center rounded-full align-middle text-muted-foreground transition-colors',
          'hover:bg-accent hover:text-foreground data-[state=open]:bg-primary/12 data-[state=open]:text-primary',
          props.class,
        )
      "
    >
      <Info class="size-4" aria-hidden="true" />
    </PopoverTrigger>
    <PopoverPortal>
      <PopoverContent
        :side="props.side"
        :side-offset="6"
        :collision-padding="12"
        class="z-50 max-w-xs rounded-xl border border-border bg-popover px-3.5 py-3 text-sm leading-relaxed font-normal text-popover-foreground shadow-xl data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=closed]:animate-out data-[state=closed]:fade-out-0"
      >
        <slot />
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>
