<script setup lang="ts">
import { VARIABLES } from '../utils/automations'

/** The variables a text may hold, as buttons that put one in the field last used. */
defineProps<{ disabled?: boolean }>()
defineEmits<{ pick: [variable: string] }>()
const { t } = useI18n()
</script>

<template>
  <div role="group" :aria-label="t('automations.variables.label')">
    <p class="mb-1 text-caption text-muted">{{ t('automations.variables.hint') }}</p>
    <ul class="flex flex-wrap gap-1">
      <li v-for="v in VARIABLES" :key="v">
        <button type="button" class="relative rounded-chip border border-outline bg-surface px-1.5 py-0.5 text-caption hit-44 hover:bg-surface-hover disabled:opacity-60" :disabled="disabled" :title="`{{${v}}}`" @click="$emit('pick', v)">{{ t(`automations.variables.${v.replace('.', '_')}`) }}</button>
      </li>
    </ul>
  </div>
</template>
