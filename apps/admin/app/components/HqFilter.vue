<script setup lang="ts">
/**
 * One single-choice filter of a filter bar: a chip that opens a menu ("Plan ▾" → "Plan: Growth ✕"). An empty string is
 * "not filtered". `sticky` filters always have a value (a period): they show it and cannot be cleared.
 */
const props = withDefaults(defineProps<{ label: string; options: { value: string; label: string }[]; sticky?: boolean; end?: boolean }>(), { sticky: false, end: false })
const model = defineModel<string>({ required: true })
const chosen = computed(() => props.options.find((o) => o.value === model.value))
</script>

<template>
  <UiMenu :label="label" :placement="end ? 'end' : 'start'" width="w-60 max-w-[80vw]">
    <template #trigger="{ toggle, attrs }">
      <UiFilterChip v-if="sticky" :label="chosen?.label ?? label" :active="false" v-bind="attrs" @click="toggle" />
      <UiFilterChip v-else :label="label" :value="chosen?.label" :active="!!chosen" v-bind="attrs" @click="toggle" @clear="model = ''" />
    </template>
    <template #default="{ close }">
      <div class="max-h-80 overflow-y-auto">
        <UiMenuItem v-for="o in options" :key="o.value" :checked="o.value === model" @click="close(); model = o.value">{{ o.label }}</UiMenuItem>
      </div>
    </template>
  </UiMenu>
</template>
