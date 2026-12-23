<script lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { ReportDeltaText } from '../composables/useReportText'

export interface ReportKpi {
  id: string
  label: string
  value: string | number
  hint?: string
  delta?: ReportDeltaText | null
  tone?: 'default' | 'danger' | 'warning' | 'success'
  /** The whole tile opens the report behind it. */
  to?: RouteLocationRaw
  /** A link under the number instead of a hint ("Open confirmations"). */
  link?: { to: RouteLocationRaw; label: string }
}
</script>

<script setup lang="ts">
/**
 * The headline numbers of a report. From `md` a row of cards; on a phone a list with the number at the end (`phone="rows"`,
 * most reports) or cards two by two (`phone="cards"`: the overview, couriers, the live view).
 * `#help-<id>` puts a UiHelp after a label.
 */
withDefaults(defineProps<{ items: ReportKpi[]; label: string; phone?: 'rows' | 'cards'; dim?: boolean }>(), { phone: 'rows', dim: false })
const NuxtLink = resolveComponent('NuxtLink')
const TONE = { default: '', danger: 'text-danger', warning: 'text-warning', success: 'text-success' } as const
const COLS: Record<number, string> = { 2: 'md:grid-cols-2', 3: 'md:grid-cols-3', 4: 'md:grid-cols-2 xl:grid-cols-4', 5: 'md:grid-cols-3 xl:grid-cols-5' }
</script>

<template>
  <section :aria-label="label" class="grid md:gap-3" :class="[COLS[items.length] ?? 'md:grid-cols-4', phone === 'cards' ? 'grid-cols-2 gap-2.5' : '', { 'opacity-60': dim }]">
    <component
      :is="i.to ? NuxtLink : 'div'"
      v-for="i in items"
      :key="i.id"
      :to="i.to"
      class="min-w-0 md:block md:rounded-card md:border md:border-line md:bg-surface md:px-4 md:py-3.5"
      :class="[phone === 'cards' ? 'rounded-card border border-line bg-surface px-3 py-2.5 max-md:last:odd:col-span-2' : 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 border-line py-2.5 max-md:border-b max-md:last:border-0', i.to ? 'transition-colors duration-fast hover:bg-surface-hover' : '']"
    >
      <p class="flex min-h-5 items-center gap-1.5 text-caption text-muted" :class="phone === 'rows' ? 'max-md:text-body' : ''">
        <span class="min-w-0">{{ i.label }}</span><slot :name="`help-${i.id}`" /><UiIcon v-if="i.to" name="chevronRight" :size="14" class="ms-auto max-md:hidden" />
      </p>
      <p class="mt-0.5 font-display text-kpi font-bold tabular-nums" :class="[TONE[i.tone ?? 'default'], phone === 'rows' ? 'max-md:row-span-2 max-md:text-end max-md:text-h2' : 'max-md:text-h2']">
        <UiNumber v-if="typeof i.value === 'number'" :value="i.value" /><bdi v-else>{{ i.value }}</bdi>
      </p>
      <p v-if="i.hint || i.delta || i.link" class="text-caption text-muted">
        <span v-if="i.hint">{{ i.hint }}</span><template v-if="i.hint && i.delta"> · </template><ReportDelta v-if="i.delta" :delta="i.delta" />
        <NuxtLink v-if="i.link" :to="i.link.to" class="relative text-indigo hit-44 hover:underline">{{ i.link.label }}</NuxtLink>
      </p>
    </component>
  </section>
</template>
