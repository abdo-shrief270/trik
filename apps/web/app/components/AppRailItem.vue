<script setup lang="ts">
/**
 * One entry of the desktop rail: an icon (or the default slot, e.g. an avatar) with its label always visible.
 * Compact: the label sits under the icon. `wide` (from `lg`): icon and label in a row. A link with `to`, else a
 * button (menu triggers pass their ARIA attributes through).
 */
defineOptions({ inheritAttrs: false })
const props = withDefaults(defineProps<{ label: string; icon?: IconName; to?: string; current?: boolean; wide?: boolean; badge?: number; badgeLabel?: string }>(), {
  icon: undefined, to: undefined, current: false, wide: false, badge: 0, badgeLabel: undefined,
})
const NuxtLink = resolveComponent('NuxtLink')
</script>

<template>
  <component
    :is="props.to ? NuxtLink : 'button'"
    v-bind="$attrs"
    :to="props.to"
    :type="props.to ? undefined : 'button'"
    class="flex min-h-14 w-full flex-col items-center justify-center gap-1 rounded-control px-1 py-2 text-xs font-medium transition-colors duration-fast"
    :class="[
      props.current ? 'bg-white/12 font-semibold text-white' : 'text-mist hover:bg-white/6 hover:text-white',
      props.wide ? 'lg:min-h-11 lg:flex-row lg:justify-start lg:gap-3 lg:px-3 lg:text-body' : '',
    ]"
    :aria-current="props.to && props.current ? 'page' : undefined"
  >
    <span class="relative grid shrink-0 place-items-center">
      <slot><UiIcon v-if="props.icon" :name="props.icon" :size="22" /></slot>
      <span v-if="props.badge > 0" class="absolute -end-3 -top-2" :class="props.wide ? 'lg:hidden' : ''" aria-hidden="true"><UiBadge tone="indigo" :count="props.badge" /></span>
    </span>
    <span class="max-w-full truncate" :class="props.wide ? 'lg:min-w-0 lg:flex-1 lg:text-start' : ''">{{ props.label }}</span>
    <span v-if="props.badge > 0 && props.wide" class="max-lg:hidden" aria-hidden="true"><UiBadge tone="indigo" :count="props.badge" /></span>
    <span v-if="props.badge > 0 && props.badgeLabel" class="sr-only">, {{ props.badgeLabel }}</span>
  </component>
</template>
