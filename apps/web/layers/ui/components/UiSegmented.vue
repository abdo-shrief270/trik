<script setup lang="ts">
/**
 * A segmented control: pick one of 2-5 short options (the board's risk filter, a chart's period).
 * It is a radio group: arrow keys move and select (mirrored in RTL), Home/End jump, Tab leaves.
 *
 *   <UiSegmented v-model="risk" :label="t('board.riskFilter')" :options="[{ value: 'all', label: t('board.all') }, …]" />
 */
const props = withDefaults(defineProps<{ label: string; options: { value: string; label: string; count?: number; disabled?: boolean }[]; size?: 'sm' | 'md'; block?: boolean }>(), {
  size: 'md',
  block: false,
})
const model = defineModel<string>({ required: true })
const refs = ref<HTMLButtonElement[]>([])

function onKey(e: KeyboardEvent, i: number) {
  const enabled = props.options.map((o, n) => (o.disabled ? -1 : n)).filter((n) => n >= 0)
  const to = rovingIndex(e.key, i, props.options.length, { rtl: getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl', enabled })
  if (to < 0) return
  e.preventDefault()
  model.value = props.options[to]!.value
  refs.value[to]?.focus()
}
// the tab stop: the selected option, or the first one when nothing matches
const stop = computed(() => Math.max(0, props.options.findIndex((o) => o.value === model.value)))
</script>

<template>
  <div role="radiogroup" :aria-label="label" class="inline-flex max-w-full gap-0.5 rounded-control bg-surface-sunken p-0.5" :class="block ? 'flex w-full' : 'self-start'">
    <button
      v-for="(o, i) in options"
      :key="o.value"
      ref="refs"
      type="button"
      role="radio"
      :aria-checked="model === o.value"
      :tabindex="i === stop ? 0 : -1"
      :disabled="o.disabled"
      class="relative inline-flex min-w-0 items-center justify-center gap-1.5 rounded-chip px-3 font-medium whitespace-nowrap transition-colors duration-fast hit-44 disabled:cursor-not-allowed disabled:opacity-55"
      :class="[size === 'sm' ? 'h-6 text-caption' : 'h-8 text-body max-md:h-10', block ? 'flex-1' : '', model === o.value ? 'bg-surface text-ink shadow-1' : 'text-muted hover:text-ink']"
      @click="model = o.value"
      @keydown="onKey($event, i)"
    >
      <span class="truncate">{{ o.label }}</span>
      <UiBadge v-if="o.count !== undefined" :count="o.count" />
    </button>
  </div>
</template>
