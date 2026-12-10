<script setup lang="ts">
import InfoTip from '@/components/InfoTip.vue'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'

/**
 * One labelled input with its error.
 *
 * `aria-invalid` and `aria-describedby` are wired up because a validation message a screen
 * reader never announces is a validation message that does not exist for that user.
 *
 * A `hint` sits behind an "i" next to the label (ADR-0046). The same text stays in the DOM as a
 * visually hidden description, so a screen reader still reads it with the field.
 */
const model = defineModel<string>({ required: true })

defineProps<{
  id: string
  label: string
  type?: string
  autocomplete?: string
  error?: string
  hint?: string
  placeholder?: string
  /** The value is wrong and a message elsewhere says so: red, and announced, without a text of its own. */
  invalid?: boolean
}>()
</script>

<template>
  <div class="space-y-1.5">
    <div class="flex items-center gap-1">
      <Label :for="id">{{ label }}</Label>
      <InfoTip v-if="hint" class="-my-1">{{ hint }}</InfoTip>
    </div>
    <Input
      :id="id"
      v-model="model"
      :type="type ?? 'text'"
      :autocomplete="autocomplete"
      :placeholder="placeholder"
      class="h-11"
      :aria-invalid="error || invalid ? 'true' : undefined"
      :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
    />
    <p v-if="hint && !error" :id="`${id}-hint`" class="sr-only">{{ hint }}</p>
    <p v-if="error" :id="`${id}-error`" class="text-xs text-destructive" role="alert">
      {{ error }}
    </p>
  </div>
</template>
