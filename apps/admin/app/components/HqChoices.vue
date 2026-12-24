<script setup lang="ts">
/** Pick one of a few, each explained: cards around native radio buttons (arrow keys, forms and screen readers work by themselves). */
withDefaults(defineProps<{ label: string; options: { value: string; label: string; hint?: string }[]; cols?: 1 | 3 | 4; disabled?: boolean }>(), { cols: 1, disabled: false })
const model = defineModel<string>({ required: true })
const name = useId()
</script>

<template>
  <fieldset :disabled="disabled">
    <legend class="sr-only">{{ label }}</legend>
    <div class="grid gap-2.5" :class="{ 1: '', 3: 'md:grid-cols-3', 4: 'sm:grid-cols-2 xl:grid-cols-4' }[cols]">
      <label
        v-for="o in options" :key="o.value" class="flex items-start gap-2.5 rounded-card border p-3 transition-colors duration-fast has-focus-visible:shadow-focus"
        :class="[model === o.value ? 'border-indigo bg-surface-selected' : 'border-line bg-surface', disabled ? '' : 'cursor-pointer hover:bg-surface-hover']"
      >
        <input v-model="model" type="radio" :name="name" :value="o.value" class="mt-0.5 size-4 shrink-0 accent-indigo !outline-none">
        <span class="min-w-0"><span class="block font-medium">{{ o.label }}</span><span v-if="o.hint" class="block text-caption text-muted">{{ o.hint }}</span><slot :name="`more-${o.value}`" /></span>
      </label>
    </div>
  </fieldset>
</template>
