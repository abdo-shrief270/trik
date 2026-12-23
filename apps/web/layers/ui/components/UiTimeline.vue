<script lang="ts">
import type { IconName } from '../utils/icons'

export interface TimelineItem {
  id: string
  title: string
  /** After the title, muted: "10:44 by Nadine". */
  meta?: string
  /** A second line: the detail. */
  body?: string
  icon?: IconName
  tone?: 'neutral' | 'info' | 'success' | 'warning' | 'danger'
}
</script>

<script setup lang="ts">
/**
 * A timeline: what happened, newest first or oldest first as you pass it. An order's history, a workspace's
 * timeline in HQ, an automation's runs.
 *
 *   <UiTimeline :label="t('order.timeline')" :items="events">
 *     <template #item="{ item }">…a custom body…</template>
 *   </UiTimeline>
 *
 * Each item: a round icon in its tone, a title, a muted `meta` after it, and a `body` line. A line joins the
 * icons. It is an ordered list for screen readers. `#item` replaces an item's body; `#empty` shows when there are none.
 */
defineProps<{ items: TimelineItem[]; label: string }>()
defineSlots<{ item?: (props: { item: TimelineItem }) => unknown; empty?: () => unknown }>()
const dot = { neutral: 'bg-surface-sunken text-soft', info: 'bg-info-bg text-info', success: 'bg-success-bg text-success', warning: 'bg-warning-bg text-warning', danger: 'bg-danger-bg text-danger' }
</script>

<template>
  <ol v-if="items.length" :aria-label="label" class="flex flex-col">
    <li v-for="(item, i) in items" :key="item.id" class="relative flex gap-3 pb-4 last:pb-0">
      <span v-if="i < items.length - 1" class="absolute start-[13px] top-7 bottom-0 w-px bg-line" aria-hidden="true" />
      <span class="grid size-[27px] shrink-0 place-items-center rounded-pill" :class="dot[item.tone ?? 'neutral']" aria-hidden="true"><UiIcon :name="item.icon ?? 'clock'" :size="14" /></span>
      <div class="min-w-0 flex-1 pt-[3px]">
        <p><span class="font-medium">{{ item.title }}</span><span v-if="item.meta" class="text-caption text-muted"> · {{ item.meta }}</span></p>
        <slot name="item" :item="item"><p v-if="item.body" class="mt-0.5 text-caption text-muted">{{ item.body }}</p></slot>
      </div>
    </li>
  </ol>
  <slot v-else name="empty" />
</template>
