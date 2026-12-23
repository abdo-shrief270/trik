<script setup lang="ts">
/**
 * A filter of a report as a chip that names what is chosen ("Store: All"). A native select lies over the chip: the phone's own
 * picker opens, the keyboard works as in any select, and nothing is cut off where the chips scroll sideways.
 */
const props = withDefaults(defineProps<{ label: string; options: { value: string; label: string }[]; icon?: IconName; bare?: boolean }>(), { icon: undefined, bare: false })
const model = defineModel<string>({ required: true })
const shown = computed(() => props.options.find((o) => o.value === model.value)?.label ?? '')
</script>

<template>
  <span class="relative inline-flex h-7 max-w-full shrink-0 items-center gap-1.5 rounded-control border border-outline bg-surface ps-2.5 pe-2 text-caption whitespace-nowrap text-ink transition-colors duration-fast hover:bg-surface-hover has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-indigo max-md:h-9">
    <UiIcon v-if="icon" :name="icon" :size="14" />
    <span class="max-w-60 truncate" aria-hidden="true"><template v-if="!bare">{{ label }}: </template><bdi>{{ shown }}</bdi></span>
    <UiIcon name="chevronDown" :size="14" class="text-muted" />
    <select v-model="model" :aria-label="label" class="absolute -inset-y-1 inset-x-0 w-full cursor-pointer text-base opacity-0">
      <option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option>
    </select>
  </span>
</template>
