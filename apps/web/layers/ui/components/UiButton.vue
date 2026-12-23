<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * A button, or a link that looks like one (`to`).
 *
 *   <UiButton :loading="saving" @click="save">{{ t('x.save') }}</UiButton>
 *   <UiButton to="/orders/new" variant="secondary"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
 *
 * Icon-only: pass `icon` and a `label` (required: it is the accessible name and the hover title) and no slot.
 *
 *   <UiButton icon="trash" :label="t('x.delete')" variant="ghost" size="sm" />
 *
 * Sizes are drawn 28 (`sm`), 36 (`md`) and 44 px (`lg`) tall; the touch target is 44 px on touch screens for all three.
 * Variants: `primary` (one per view), `secondary`, `ghost`, `danger` (the confirm of a destructive dialog),
 * `danger-quiet` (a destructive action among others: red text, no fill) and `light` (on a dark surface).
 */
const props = defineProps({
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  variant: { type: String as PropType<'primary' | 'secondary' | 'ghost' | 'danger' | 'danger-quiet' | 'light'>, default: 'primary' },
  size: { type: String as PropType<'sm' | 'md' | 'lg'>, default: 'md' },
  type: { type: String as PropType<'button' | 'submit'>, default: 'button' },
  loading: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  block: { type: Boolean, default: false },
  icon: { type: String as PropType<IconName>, default: undefined },
  label: { type: String, default: undefined },
})
const slots = useSlots()
const iconOnly = computed(() => !!props.icon && !slots.default)
if (import.meta.dev) {
  watchEffect(() => {
    if (iconOnly.value && !props.label) console.warn('[UiButton] an icon-only button needs a `label` (its accessible name)')
  })
}

const classes = computed(() => [
  'ui-press relative inline-flex select-none items-center justify-center gap-1.5 rounded-control border font-medium whitespace-nowrap transition-colors duration-fast hit-44',
  'disabled:cursor-not-allowed disabled:opacity-55 aria-disabled:pointer-events-none aria-disabled:opacity-55',
  iconOnly.value
    ? { sm: 'size-7', md: 'size-9', lg: 'size-11' }[props.size]
    : { sm: 'h-7 px-2.5 text-caption', md: 'h-9 px-3 text-body', lg: 'h-11 px-4 text-body' }[props.size],
  {
    primary: 'border-transparent bg-indigo text-white hover:bg-indigo-strong',
    secondary: 'border-outline bg-surface text-ink hover:bg-surface-hover',
    ghost: 'border-transparent text-ink hover:bg-surface-hover',
    danger: 'border-transparent bg-danger text-white hover:bg-danger-strong',
    'danger-quiet': 'border-outline bg-surface text-danger hover:bg-danger-bg',
    light: 'border-transparent bg-surface text-ink hover:bg-surface-hover',
  }[props.variant],
  props.block ? 'w-full' : '',
])
const iconSize = computed(() => ({ sm: 14, md: 16, lg: 18 })[props.size])
const name = computed(() => (iconOnly.value ? props.label : undefined))
</script>

<template>
  <NuxtLink v-if="to" :to="to" :class="classes" :aria-disabled="disabled || undefined" :aria-label="name" :title="name">
    <UiIcon v-if="icon" :name="icon" :size="iconSize" />
    <slot />
  </NuxtLink>
  <button v-else :type="type" :class="classes" :disabled="disabled || loading" :aria-busy="loading || undefined" :aria-label="name" :title="name">
    <UiSpinner v-if="loading" class="absolute" :size="size === 'sm' ? 14 : 16" />
    <span class="inline-flex items-center gap-1.5" :class="{ invisible: loading }">
      <UiIcon v-if="icon" :name="icon" :size="iconSize" />
      <slot />
    </span>
  </button>
</template>
