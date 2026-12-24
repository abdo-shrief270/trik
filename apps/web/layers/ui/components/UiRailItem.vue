<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * One entry of the rail: a 40 px icon button with a tooltip (its `label`, which is also its accessible name), an
 * optional count badge, and `current` for the section the page belongs to. A link with `to`, else a button (menu
 * triggers pass their ARIA attributes and `@click` through). The default slot replaces the icon (an avatar).
 *
 *   <UiRailItem to="/confirmations" icon="confirm" :label="t('nav.confirmations')" :current="section === 'confirmations'" :badge="waiting" :badge-label="t('shell.waitingCount', { n: waiting })" />
 *
 * `mark="new"` draws the small dot of a feature that was just turned on (M9), when there is no badge.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps({
  label: { type: String, required: true },
  icon: { type: String as PropType<IconName>, default: undefined },
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  current: { type: Boolean, default: false },
  badge: { type: Number, default: 0 },
  /** Read after the label by screen readers: "7 unread". */
  badgeLabel: { type: String, default: undefined },
  mark: { type: String as PropType<'new'>, default: undefined },
  /** The tooltip's key cap (a shortcut). */
  keys: { type: String, default: undefined },
})
const tone = inject(UI_RAIL_TONE, 'light')
const NuxtLink = resolveComponent('NuxtLink')
const look = computed(() =>
  tone === 'night'
    ? props.current ? 'bg-ink-3 text-white' : 'text-mist hover:bg-ink-2 hover:text-white'
    : props.current ? 'bg-indigo-soft text-indigo' : 'text-muted hover:bg-surface-hover hover:text-ink',
)
</script>

<template>
  <li class="list-none">
    <UiTooltip :text="label" side="end" :describe="false" :keys="keys">
      <component
        :is="to ? NuxtLink : 'button'"
        v-bind="$attrs"
        :to="to"
        :type="to ? undefined : 'button'"
        class="relative grid size-10 place-items-center rounded-card transition-colors duration-fast hit-44"
        :class="look"
        :aria-label="badge > 0 && badgeLabel ? `${label}, ${badgeLabel}` : label"
        :aria-current="to && current ? 'page' : undefined"
      >
        <slot><UiIcon v-if="icon" :name="icon" :size="20" /></slot>
        <span v-if="badge > 0" class="absolute end-[3px] top-1" aria-hidden="true"><UiBadge tone="alert" :count="badge" /></span>
        <span v-else-if="mark === 'new'" class="absolute end-1.5 top-1.5 size-2 rounded-pill bg-indigo" aria-hidden="true" />
      </component>
    </UiTooltip>
  </li>
</template>
