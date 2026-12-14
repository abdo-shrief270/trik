<script setup lang="ts">
/**
 * An on/off setting that applies at once (use UiCheckbox inside a form that is saved later).
 * `role="switch"`: Space and Enter toggle; the label is the accessible name, the description is read after it.
 *
 *   <UiSwitch v-model="rules.enabled" :label="t('rules.autoRemind')" :description="t('rules.autoRemindHint')" />
 *
 * On is indigo: lime is reserved for a confirmed order.
 */
withDefaults(defineProps<{ label: string; description?: string; disabled?: boolean; loading?: boolean; hideLabel?: boolean }>(), {
  description: undefined,
  disabled: false,
  loading: false,
  hideLabel: false,
})
const model = defineModel<boolean>({ default: false })
const id = useId()
</script>

<template>
  <div class="flex items-start justify-between gap-4">
    <div v-if="!hideLabel" class="min-w-0">
      <label :id="`${id}-label`" :for="id" class="text-body font-medium">{{ label }}</label>
      <p v-if="description" :id="`${id}-description`" class="mt-0.5 text-caption text-muted">{{ description }}</p>
    </div>
    <button
      :id="id"
      type="button"
      role="switch"
      :aria-checked="model"
      :aria-label="hideLabel ? label : undefined"
      :aria-labelledby="hideLabel ? undefined : `${id}-label`"
      :aria-describedby="description && !hideLabel ? `${id}-description` : undefined"
      :aria-busy="loading || undefined"
      :disabled="disabled || loading"
      class="relative h-6 w-11 shrink-0 rounded-chip transition-colors duration-base hit-44 disabled:cursor-not-allowed disabled:opacity-55"
      :class="model ? 'bg-indigo' : 'bg-line-strong'"
      @click="model = !model"
    >
      <span
        class="absolute top-0.5 size-5 rounded-chip bg-white shadow-1 transition-[inset-inline-start] duration-base"
        :class="model ? 'start-[calc(100%-1.375rem)]' : 'start-0.5'"
        aria-hidden="true"
      />
    </button>
  </div>
</template>
