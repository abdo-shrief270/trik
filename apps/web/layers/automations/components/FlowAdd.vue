<script setup lang="ts">
import type { Slot } from '../utils/flow'

/** The line between two steps, with the place to add one. On a mouse the "+" shows when the pointer or the keyboard is near; on touch always. */
defineProps<{ at: Slot; last?: boolean }>()
const emit = defineEmits<{ add: [slot: Slot] }>()
const { t } = useI18n()
const { editable } = useAutomationEditorContext()
</script>

<template>
  <div v-if="last && editable" class="flex flex-col items-center">
    <span class="h-4 w-px bg-line-strong" aria-hidden="true" />
    <button type="button" class="flex w-full items-center justify-center gap-1.5 rounded-card border border-dashed border-outline bg-surface px-3 py-2 text-caption text-muted hover:border-indigo hover:text-indigo" data-add-step @click="emit('add', at)">
      <UiIcon name="plus" :size="14" />{{ t('automations.add.here') }}
    </button>
  </div>
  <div v-else-if="!last" class="group relative mx-auto flex h-8 w-16 items-center justify-center">
    <span class="absolute inset-y-0 start-1/2 w-px bg-line-strong" aria-hidden="true" />
    <button
      v-if="editable" type="button" class="relative grid size-6 place-items-center rounded-pill border border-outline bg-surface text-muted opacity-0 transition-opacity duration-fast hit-44 group-hover:opacity-100 hover:border-indigo hover:text-indigo focus-visible:opacity-100 pointer-coarse:opacity-100"
      :aria-label="t('automations.add.here')" data-add-step @click="emit('add', at)"
    ><UiIcon name="plus" :size="14" /></button>
  </div>
</template>
