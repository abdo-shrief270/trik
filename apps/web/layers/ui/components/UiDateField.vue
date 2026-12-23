<script setup lang="ts">
/**
 * A labelled native date picker (the model is "YYYY-MM-DD", or "" when empty). The platform's own picker is used on
 * purpose: it is the accessible one on phones. Note that the browser, not the page, chooses how the field shows the
 * date; format the value with `formatDate()` wherever you print it.
 *
 *   <UiDateField v-model="from" :label="t('board.from')" :max="today" />
 */
withDefaults(
  defineProps<{ label: string; hint?: string; error?: string; min?: string; max?: string; required?: boolean; disabled?: boolean; hideLabel?: boolean }>(),
  { hint: undefined, error: undefined, min: undefined, max: undefined, required: false, disabled: false, hideLabel: false },
)
const model = defineModel<string>({ default: '' })
</script>

<template>
  <UiField v-slot="{ id, describedBy: ids, invalid }" :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <input
      :id="id"
      v-model="model"
      type="date"
      :min="min"
      :max="max"
      :required="required"
      :disabled="disabled"
      :aria-invalid="invalid"
      :aria-describedby="ids"
      class="h-9 max-md:h-11 max-md:text-base w-full min-w-0 rounded-control border bg-surface px-2.5 text-body tabular-nums transition-[border-color,box-shadow] duration-fast outline-none focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-surface-sunken"
      :class="error ? 'border-danger' : 'border-line-strong'"
    >
  </UiField>
</template>
