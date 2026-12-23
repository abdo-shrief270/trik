<script setup lang="ts">
/** A date and a time on the workspace's clock (the platform's own picker). The model is a `datetime-local` value or "". */
withDefaults(defineProps<{ label: string; hint?: string; error?: string; min?: string; disabled?: boolean; hideLabel?: boolean }>(), { hint: undefined, error: undefined, min: undefined })
const model = defineModel<string>({ default: '' })
</script>

<template>
  <UiField :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <template #default="{ id, describedBy, invalid }">
      <input :id="id" v-model="model" type="datetime-local" dir="ltr" :min="min" :disabled="disabled" :aria-describedby="describedBy" :aria-invalid="invalid" class="h-9 w-full min-w-0 rounded-control border bg-surface px-2.5 outline-none focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-surface-sunken disabled:text-muted max-md:h-11 max-md:text-base" :class="error ? 'border-danger' : 'border-line-strong'">
    </template>
  </UiField>
</template>
