<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * A stat tile: a label, one big number, and optionally a change and a hint. For home, results and the HQ overview.
 *
 *   <UiStat :label="t('results.confirmation')" :value="formatPercent(rate, locale)" :delta="t('results.points', { n: '+4.2' })"
 *     delta-tone="success" delta-direction="up" :hint="t('results.vsBefore')" />
 *
 * `value` is shown as given when it is a string (format it with the shared formatters); a number is formatted with
 * Western digits. The tone of a change is never colour alone: the arrow and the text carry it too.
 * `to` makes the whole tile a link. Slots: `help` (a UiHelp after the label), default (a sparkline or extra line).
 * For the row of numbers at the top of a work page use UiKpi: the same tile, and its number counts up once.
 */
const props = defineProps({
  label: { type: String, required: true },
  value: { type: [String, Number] as PropType<string | number | null>, default: null },
  delta: { type: String, default: undefined },
  deltaTone: { type: String as PropType<Tone>, default: 'neutral' },
  deltaDirection: { type: String as PropType<'up' | 'down' | 'flat'>, default: undefined },
  hint: { type: String, default: undefined },
  loading: { type: Boolean, default: false },
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  tone: { type: String as PropType<'default' | 'danger' | 'warning' | 'success'>, default: 'default' },
  size: { type: String as PropType<'md' | 'lg'>, default: 'md' },
})
const { locale } = useI18n()
// resolved here, not in the template: there the build leaves the name as text, and the card was a dead <nuxtlink>
const NuxtLink = resolveComponent('NuxtLink')
const shown = computed(() => (props.value === null || props.value === undefined ? '—' : typeof props.value === 'number' ? formatNumber(props.value, locale.value) : props.value))
const arrow = computed(() => (props.deltaDirection === 'up' ? 'arrowUp' : props.deltaDirection === 'down' ? 'arrowDown' : props.deltaDirection === 'flat' ? 'minus' : null))
</script>

<template>
  <component
    :is="to ? NuxtLink : 'div'"
    :to="to"
    class="block rounded-card border border-line bg-surface px-4 py-3.5"
    :class="{ 'transition-colors duration-fast hover:bg-surface-hover': to }"
  >
    <div class="flex min-h-5 items-center gap-1.5">
      <p class="text-caption text-muted">{{ label }}</p>
      <slot name="help" />
    </div>
    <UiSkeleton v-if="loading" class="mt-1.5 h-6 w-20" />
    <p
      v-else
      class="mt-0.5 font-display font-bold tabular-nums"
      :class="[size === 'lg' ? 'text-display' : 'text-kpi', { default: '', danger: 'text-danger', warning: 'text-warning', success: 'text-success' }[tone]]"
    ><bdi>{{ shown }}</bdi></p>
    <p v-if="(delta || hint) && !loading" class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-caption text-muted">
      <span v-if="delta" class="inline-flex items-center gap-1 rounded-chip px-1.5 text-xs/5 font-medium tabular-nums" :class="TONE_SOFT[deltaTone]">
        <UiIcon v-if="arrow" :name="arrow" :size="12" /><bdi>{{ delta }}</bdi>
      </span>
      <span v-if="hint">{{ hint }}</span>
    </p>
    <slot />
  </component>
</template>
