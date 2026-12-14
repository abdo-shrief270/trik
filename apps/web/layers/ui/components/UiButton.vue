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
 * `size="sm"` is drawn 36 px tall but its touch target is 44 px on touch screens.
 */
const props = defineProps({
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  variant: { type: String as PropType<'primary' | 'secondary' | 'ghost' | 'danger' | 'light'>, default: 'primary' },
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
  'relative inline-flex select-none items-center justify-center gap-2 rounded-control font-semibold whitespace-nowrap transition-colors duration-150',
  'disabled:cursor-not-allowed disabled:opacity-55 aria-disabled:pointer-events-none aria-disabled:opacity-55',
  iconOnly.value
    ? { sm: 'size-9 hit-44', md: 'size-11', lg: 'size-12' }[props.size]
    : { sm: 'h-9 px-3 text-sm hit-44', md: 'h-11 px-4 text-body', lg: 'h-12 px-6 text-base' }[props.size],
  {
    primary: 'bg-indigo text-white hover:bg-indigo-strong',
    secondary: 'border border-line bg-surface text-ink hover:bg-paper',
    ghost: 'text-ink hover:bg-ink/5',
    danger: 'bg-danger text-white hover:bg-danger-strong',
    light: 'bg-white text-ink hover:bg-indigo-soft',
  }[props.variant],
  props.block ? 'w-full' : '',
])
const iconSize = computed(() => ({ sm: 16, md: 18, lg: 20 })[props.size])
const name = computed(() => (iconOnly.value ? props.label : undefined))
</script>

<template>
  <NuxtLink v-if="to" :to="to" :class="classes" :aria-disabled="disabled || undefined" :aria-label="name" :title="name">
    <UiIcon v-if="icon" :name="icon" :size="iconSize" />
    <slot />
  </NuxtLink>
  <button v-else :type="type" :class="classes" :disabled="disabled || loading" :aria-busy="loading || undefined" :aria-label="name" :title="name">
    <UiSpinner v-if="loading" class="absolute" />
    <span class="inline-flex items-center gap-2" :class="{ invisible: loading }">
      <UiIcon v-if="icon" :name="icon" :size="iconSize" />
      <slot />
    </span>
  </button>
</template>
