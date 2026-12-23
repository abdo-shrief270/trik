<script setup lang="ts" generic="T extends string">
/**
 * A choice between a few options that each need a sentence (your status, what happens past the plan's orders):
 * radio cards, side by side from `md` (`columns`), stacked on a phone. Arrow keys move, as in any radio group.
 *
 *   <SettingsChoice v-model="status" :label="t('profile.status')" :options="[{ value: 'online', label: …, hint: … }]" columns />
 *
 * `#option` (`{ option }`) puts something before the label (a status dot).
 */
const props = withDefaults(defineProps<{ label: string; options: { value: T; label: string; hint?: string; disabled?: boolean }[]; columns?: boolean; disabled?: boolean }>(), { columns: false, disabled: false })
const model = defineModel<T>({ required: true })
const name = useId()
</script>

<template>
  <div role="radiogroup" :aria-label="label" class="grid gap-2.5" :class="columns ? 'md:grid-flow-col md:auto-cols-fr' : ''">
    <label
      v-for="o in props.options"
      :key="o.value"
      class="relative flex min-w-0 cursor-pointer items-start gap-2.5 rounded-card border px-3.5 py-3 transition-colors duration-fast has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-55 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-indigo"
      :class="model === o.value ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'"
    >
      <input v-model="model" type="radio" :name="name" :value="o.value" :disabled="disabled || o.disabled" class="mt-0.5 size-4 shrink-0 accent-indigo">
      <span class="min-w-0">
        <span class="flex items-center gap-1.5 font-medium"><slot name="option" :option="o" />{{ o.label }}</span>
        <span v-if="o.hint" class="mt-0.5 block text-caption text-muted">{{ o.hint }}</span>
      </span>
    </label>
  </div>
</template>
