<script setup lang="ts">
/**
 * The frame every form control shares: label, optional help, hint and error, with the ids wired for screen readers.
 * Used inside UiInput, UiSelect, UiTextarea, UiDateField; use it directly to label a custom control:
 *
 *   <UiField :label="t('x.color')" :hint="t('x.colorHint')" v-slot="{ id, describedBy, invalid }">
 *     <MyPicker :id="id" :aria-describedby="describedBy" :aria-invalid="invalid" />
 *   </UiField>
 *
 * `describedby` adds the id of something outside the field that also describes it (a list of password rules under
 * the input): it is read after the field's own error or hint.
 */
const props = withDefaults(defineProps<{ label: string; hint?: string; error?: string; hideLabel?: boolean; id?: string; describedby?: string }>(), {
  hint: undefined,
  describedby: undefined,
  error: undefined,
  hideLabel: false,
  id: undefined,
})
const auto = useId()
const fieldId = computed(() => props.id ?? auto)
const ids = computed(() => describedBy(props.error && `${fieldId.value}-error`, props.hint && !props.error && `${fieldId.value}-hint`, props.describedby))
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div v-if="$slots.help" class="-my-0.5 flex items-center gap-1.5" :class="{ 'sr-only': hideLabel }">
      <label :for="fieldId" class="text-sm font-semibold">{{ label }}</label>
      <slot name="help" />
    </div>
    <label v-else :for="fieldId" class="text-sm font-semibold" :class="{ 'sr-only': hideLabel }">{{ label }}</label>
    <slot :id="fieldId" :described-by="ids" :invalid="!!error || undefined" />
    <p v-if="hint && !error" :id="`${fieldId}-hint`" class="text-caption text-muted">{{ hint }}</p>
    <p v-if="error" :id="`${fieldId}-error`" class="flex items-center gap-1.5 text-caption text-danger">
      <UiIcon name="alert" :size="14" />{{ error }}
    </p>
  </div>
</template>
