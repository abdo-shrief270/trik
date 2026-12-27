<script lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import type { IconName } from '../utils/icons'

export interface SideItem {
  key: string
  label: string
  to?: RouteLocationRaw
  icon?: IconName
  /** A count after the label; `null` or undefined shows nothing (0 is shown: the queue exists). A text is shown as it is ("999+"). */
  count?: number | string | null
  /** A few quiet words after the label, instead of the count: who shares a view. */
  note?: string
  /** Drawn quietly: there, but not for this person. */
  muted?: boolean
  /** `danger`: the count is a red chip (high risk, returned). */
  tone?: 'default' | 'danger'
  active?: boolean
  /** A feature's state mark (M9): a dot for new, a lock, "Soon", "Beta" (UiFeatureMark). One mark, instead of the count. */
  mark?: 'new' | 'locked' | 'soon' | 'beta' | 'pilot' | 'off'
}
</script>

<script setup lang="ts">
/**
 * A titled group of links in the side panel, with counts: the inbox's queues, a list's status filter, the settings
 * sections. Put several inside UiFrame's `#side` slot.
 *
 *   <UiSideGroup :title="t('orders.status')" :items="statuses" collapsible @select="(key) => (status = key)" />
 *
 * - An item with `to` is a link (`aria-current="page"` when `active`); without it a button that emits `select(key)`
 *   (`aria-pressed`).
 * - `collapsible`: the title is a button that folds the group; the choice is kept per title in this tab.
 * - `#item` (`{ item }`) replaces the icon: an avatar with a presence dot, a channel's icon.
 * - `#action` puts one small control at the end of the title row (a "+" to add a saved view).
 * - Counts use Western digits and are not live regions.
 */
const props = withDefaults(defineProps<{ title: string; items: SideItem[]; collapsible?: boolean }>(), { collapsible: false })
defineEmits<{ select: [key: string] }>()
defineSlots<{ item?: (props: { item: SideItem }) => unknown; action?: () => unknown }>()
const { locale } = useI18n()
const id = useId()
const NuxtLink = resolveComponent('NuxtLink')

const { folded: closed, toggle } = useFolded(() => props.title, props.collapsible)
const row = (item: SideItem) => [
  'relative flex min-h-[31px] w-full items-center gap-2 rounded-control px-2 py-[5px] text-start transition-colors duration-fast max-md:min-h-11',
  item.active ? 'bg-indigo-soft font-semibold text-indigo-strong' : item.muted || item.mark === 'locked' || item.mark === 'soon' || item.mark === 'off' ? 'text-muted hover:bg-surface-hover' : 'text-ink hover:bg-surface-hover',
]
</script>

<template>
  <section class="mt-3.5 first:mt-0" :aria-labelledby="`${id}-title`">
    <div class="flex items-center gap-1 px-2 pb-1 text-xs font-semibold text-muted">
      <button v-if="collapsible" :id="`${id}-title`" type="button" class="relative -ms-1 flex min-w-0 flex-1 items-center gap-1 rounded-chip px-1 text-start hit-44 hover:text-ink" :aria-expanded="!closed" :aria-controls="`${id}-list`" @click="toggle">
        <UiIcon :name="closed ? 'chevronRight' : 'chevronDown'" :size="14" /><span class="truncate">{{ title }}</span>
      </button>
      <h2 v-else :id="`${id}-title`" class="min-w-0 flex-1 truncate">{{ title }}</h2>
      <slot name="action" />
    </div>
    <ul v-show="!closed" :id="`${id}-list`" class="flex flex-col gap-px">
      <li v-for="item in items" :key="item.key">
        <component
          :is="item.to ? NuxtLink : 'button'"
          :to="item.to"
          :type="item.to ? undefined : 'button'"
          :class="row(item)"
          :aria-current="item.to && item.active ? 'page' : undefined"
          :aria-pressed="item.to ? undefined : !!item.active"
          @click="$emit('select', item.key)"
        >
          <slot name="item" :item="item"><UiIcon v-if="item.icon" :name="item.icon" :size="15" class="shrink-0" /></slot>
          <!-- a name in the other script starts where the others do, and is cut at its own end -->
          <span class="min-w-0 flex-1"><bdi class="block w-fit max-w-full truncate">{{ item.label }}</bdi></span>
          <UiFeatureMark v-if="item.mark" :state="item.mark" />
          <template v-else-if="item.count !== null && item.count !== undefined">
            <UiChip v-if="item.tone === 'danger'" tone="bad" class="tabular-nums">{{ countText(item.count, locale) }}</UiChip>
            <span v-else class="text-caption tabular-nums" :class="item.active ? '' : 'text-muted'">{{ countText(item.count, locale) }}</span>
          </template>
          <span v-else-if="item.note" class="max-w-20 shrink-0 truncate text-caption font-normal text-muted"><bdi>{{ item.note }}</bdi></span>
        </component>
      </li>
    </ul>
  </section>
</template>
