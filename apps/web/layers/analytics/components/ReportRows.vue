<script lang="ts">
import type { ChipTone } from '../../ui/utils/kit'

export interface ReportRow {
  id: string
  title: string
  sub?: string
  /** At the end of the first line: a number, an amount. */
  end?: string
  endNote?: string
  endTone?: 'default' | 'danger' | 'warning' | 'success'
  chip?: { tone: ChipTone; text: string }
  /** The numbers under it: "Sent 500 · Delivered 486". */
  facts?: { label: string; value: string }[]
  line?: string
  to?: string
}
</script>

<script setup lang="ts">
/**
 * A report's table on a phone, as drawn: one row per item with its name, its number at the end, and its other numbers in a
 * line under it. With `pick` a row opens in place: `#open` shows under the picked row.
 */
defineProps<{ rows: ReportRow[]; label: string; pick?: boolean; current?: string | null }>()
defineEmits<{ pick: [id: string] }>()
const NuxtLink = resolveComponent('NuxtLink')
const TONE = { default: '', danger: 'text-danger', warning: 'text-warning', success: 'text-success' } as const
</script>

<template>
  <ul :aria-label="label" class="divide-y divide-line-soft">
    <li v-for="r in rows" :key="r.id" :class="current === r.id ? '-mx-4 bg-surface-selected px-4' : ''">
      <component :is="pick ? 'button' : r.to ? NuxtLink : 'div'" :type="pick ? 'button' : undefined" :to="r.to" :aria-expanded="pick ? current === r.id : undefined" class="block w-full py-3 text-start" @click="pick && $emit('pick', r.id)">
        <span class="flex items-start justify-between gap-3">
          <span class="min-w-0"><bdi class="font-semibold break-words">{{ r.title }}</bdi><span v-if="r.sub" class="block text-caption text-muted">{{ r.sub }}</span></span>
          <span class="flex shrink-0 flex-col items-end gap-1 text-end">
            <span v-if="r.end" class="font-semibold tabular-nums" :class="TONE[r.endTone ?? 'default']"><bdi>{{ r.end }}</bdi></span>
            <span v-if="r.endNote" class="text-caption text-muted">{{ r.endNote }}</span>
            <UiChip v-if="r.chip" :tone="r.chip.tone">{{ r.chip.text }}</UiChip>
          </span>
        </span>
        <span v-if="r.facts?.length" class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-caption text-muted"><span v-for="f in r.facts" :key="f.label">{{ f.label }} <bdi class="font-semibold text-ink tabular-nums">{{ f.value }}</bdi></span></span>
        <span v-if="r.line" class="mt-0.5 block text-caption text-muted">{{ r.line }}</span>
      </component>
      <slot v-if="current === r.id" name="open" :row="r" />
    </li>
  </ul>
</template>
