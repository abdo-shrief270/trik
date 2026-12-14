<script setup lang="ts">
/**
 * A native date-and-time picker with the kit's field frame (kit candidate: UiDateTimeField; the kit's UiDateField
 * picks a date only). The model is the input's own value, `YYYY-MM-DDTHH:mm` in the browser's time zone, or ''.
 *
 *   <HqDateTimeField v-model="form.starts_at" :label="t('ann.starts')" />
 */
withDefaults(defineProps<{ label: string; hint?: string; error?: string; required?: boolean; disabled?: boolean }>(), {
  hint: undefined,
  error: undefined,
  required: false,
  disabled: false,
})
const model = defineModel<string>({ default: '' })
</script>

<template>
  <UiField v-slot="{ id, describedBy: ids, invalid }" :label="label" :hint="hint" :error="error">
    <input
      :id="id"
      v-model="model"
      type="datetime-local"
      :required="required"
      :disabled="disabled"
      :aria-invalid="invalid"
      :aria-describedby="ids"
      class="h-11 w-full min-w-0 rounded-control border bg-surface px-3.5 text-body tabular-nums transition-[border-color,box-shadow] duration-fast outline-none focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-paper"
      :class="error ? 'border-danger' : 'border-line-strong'"
    >
  </UiField>
</template>
