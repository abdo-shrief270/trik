<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * A KPI card: a label, one number, one line under it. The row of four at the top of Home, a report or the HQ
 * overview. A number counts up once on first load and never on a poll; a string is shown as given (money, a
 * percentage: format it with the shared formatters).
 *
 *   <UiKpi :label="t('home.waiting')" :value="stats?.waiting ?? null" :hint="t('home.waitingHint', { n })" to="/confirmations" />
 *   <UiKpi :label="t('home.calls')" :value="9" tone="danger" :loading="pending" />
 *
 * `tone` colours the number (and says nothing by colour alone: the label carries the meaning). `to` makes the card
 * a link: it changes background on hover, it never lifts or tilts. `loading` shows the skeleton of the same size.
 * Slots: `help` (a UiHelp after the label), default (a bar, a sparkline).
 */
const props = defineProps({
  label: { type: String, required: true },
  value: { type: [String, Number] as PropType<string | number | null>, default: null },
  hint: { type: String, default: undefined },
  tone: { type: String as PropType<'default' | 'danger' | 'warning' | 'success'>, default: 'default' },
  loading: { type: Boolean, default: false },
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
})
const NuxtLink = resolveComponent('NuxtLink')
</script>

<template>
  <component :is="to ? NuxtLink : 'div'" :to="to" class="block rounded-card border border-line bg-surface px-4 py-3.5" :class="{ 'transition-colors duration-fast hover:bg-surface-hover': to }" :aria-busy="loading || undefined">
    <div class="flex min-h-[18px] items-center gap-1.5">
      <p class="text-caption text-muted">{{ label }}</p>
      <slot name="help" />
    </div>
    <UiSkeleton v-if="loading" class="mt-1.5 mb-1 h-6 w-16" />
    <p v-else class="mt-0.5 font-display text-kpi font-bold" :class="{ default: 'text-ink', danger: 'text-danger', warning: 'text-warning', success: 'text-success' }[tone]">
      <UiNumber v-if="typeof props.value === 'number'" :value="props.value" />
      <bdi v-else>{{ props.value ?? '—' }}</bdi>
    </p>
    <UiSkeleton v-if="loading && hint" class="mt-1.5 h-3 w-28" />
    <p v-else-if="hint" class="text-caption text-muted">{{ hint }}</p>
    <slot />
  </component>
</template>
