<script setup lang="ts">
/**
 * A checkbox with its label (and an optional second line). Native input underneath: Space toggles, forms work.
 *
 *   <UiCheckbox v-model="agree" :label="t('x.agree')" :description="t('x.agreeHint')" />
 *
 * In a table row there is no room for text: pass `hide-label` and the label becomes the accessible name only.
 * `indeterminate` draws a dash (a "select all" with some rows selected).
 */
const props = withDefaults(defineProps<{ label: string; description?: string; hideLabel?: boolean; indeterminate?: boolean; disabled?: boolean; error?: string }>(), {
  description: undefined,
  hideLabel: false,
  indeterminate: false,
  disabled: false,
  error: undefined,
})
const model = defineModel<boolean>({ default: false })
const id = useId()
const input = ref<HTMLInputElement | null>(null)
// `indeterminate` is a DOM property, not an attribute
watchEffect(() => {
  if (input.value) input.value.indeterminate = props.indeterminate
})
</script>

<template>
  <div class="flex flex-col gap-1">
    <label class="inline-flex items-start gap-2.5" :class="disabled ? 'cursor-not-allowed opacity-55' : 'cursor-pointer'">
      <span class="relative mt-[2.5px] grid size-4 shrink-0 place-items-center hit-44">
        <input
          :id="id"
          ref="input"
          v-model="model"
          type="checkbox"
          :disabled="disabled"
          :aria-label="hideLabel ? label : undefined"
          :aria-describedby="describedBy(error && `${id}-error`, description && !hideLabel && `${id}-description`)"
          :aria-invalid="!!error || undefined"
          class="peer size-4 cursor-[inherit] appearance-none rounded-chip border-[1.5px] bg-surface transition-colors duration-fast checked:border-indigo checked:bg-indigo indeterminate:border-indigo indeterminate:bg-indigo"
          :class="error ? 'border-danger' : 'border-line-strong'"
        >
        <UiIcon name="check" :size="12" :stroke="3" class="pointer-events-none absolute text-white opacity-0 peer-checked:opacity-100 peer-indeterminate:opacity-0" />
        <UiIcon name="minus" :size="12" :stroke="3" class="pointer-events-none absolute text-white opacity-0 peer-indeterminate:opacity-100" />
      </span>
      <span v-if="!hideLabel" class="min-w-0 text-body">
        <span><slot>{{ label }}</slot></span>
        <span v-if="description" :id="`${id}-description`" class="mt-0.5 block text-caption text-muted">{{ description }}</span>
      </span>
    </label>
    <p v-if="error" :id="`${id}-error`" class="flex items-center gap-1.5 text-caption text-danger"><UiIcon name="alert" :size="14" />{{ error }}</p>
  </div>
</template>
