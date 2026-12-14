<script setup lang="ts">
/**
 * A native select (keyboard and screen readers work everywhere) styled like UiInput.
 *
 *   <UiSelect v-model="role" :label="t('team.role')" :options="roles" :error="errors.role" required />
 *
 * `placeholder` adds a first, unselectable "Choose…" option for an empty model.
 */
withDefaults(
  defineProps<{
    label: string
    options: { value: string; label: string; disabled?: boolean }[]
    hint?: string
    error?: string
    disabled?: boolean
    required?: boolean
    placeholder?: string
    hideLabel?: boolean
  }>(),
  { hint: undefined, error: undefined, disabled: false, required: false, placeholder: undefined, hideLabel: false },
)
const model = defineModel<string>({ required: true })
</script>

<template>
  <UiField :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <template v-if="$slots.help" #help><slot name="help" /></template>
    <template #default="{ id, describedBy: ids, invalid }">
      <div class="relative">
        <select
          :id="id"
          v-model="model"
          :disabled="disabled"
          :required="required"
          :aria-invalid="invalid"
          :aria-describedby="ids"
          class="h-11 w-full appearance-none rounded-control border bg-surface ps-3.5 pe-10 text-body transition-[border-color,box-shadow] duration-fast outline-none focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-paper disabled:text-muted"
          :class="error ? 'border-danger' : 'border-line-strong'"
        >
          <option v-if="placeholder" value="" disabled>{{ placeholder }}</option>
          <option v-for="o in options" :key="o.value" :value="o.value" :disabled="o.disabled">{{ o.label }}</option>
        </select>
        <UiIcon name="chevronDown" :size="18" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
      </div>
    </template>
  </UiField>
</template>
