<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { NuxtLink } from '#components'

const props = withDefaults(
  defineProps<{
    to?: RouteLocationRaw
    /** `primary` indigo, `ghost` outlined on a light surface, `light` white on the indigo band. */
    variant?: 'primary' | 'light' | 'ghost'
    size?: 'md' | 'lg'
    type?: 'button' | 'submit'
    disabled?: boolean
    magnetic?: boolean
    arrow?: boolean
    /** The chat bubble before the label: the buttons that open WhatsApp. */
    chat?: boolean
  }>(),
  { to: undefined, variant: 'primary', size: 'md', type: 'button', magnetic: false, arrow: false, chat: false },
)

const { style, move, leave } = useMagnetic(0.2)

// The same tokens as the kit's UiButton (apps/web/layers/ui). The landing adds what only a marketing page needs:
// the larger size, a button for the indigo band, the arrow, the chat icon and the magnetic hover.
const classes = computed(() => [
  'group relative inline-flex select-none items-center justify-center gap-2 rounded-card border font-semibold whitespace-nowrap',
  'transition-[background-color,border-color,color,transform] duration-base ease-out-expo disabled:cursor-not-allowed disabled:opacity-55',
  props.size === 'lg' ? 'min-h-12 px-5 text-base max-sm:min-h-14' : 'min-h-11 px-4 text-[15px]',
  {
    primary: 'border-indigo bg-indigo text-white hover:border-indigo-strong hover:bg-indigo-strong',
    light: 'border-transparent bg-(--trik-color-white) text-(--trik-color-night) hover:bg-(--trik-color-indigo-soft)',
    ghost: 'border-outline bg-surface text-text hover:bg-surface-hover',
  }[props.variant],
])
</script>

<template>
  <component
    :is="to ? NuxtLink : 'button'"
    :to="to"
    :type="to ? undefined : type"
    :disabled="to ? undefined : disabled"
    :class="classes"
    :style="magnetic ? style : undefined"
    @pointermove="magnetic && move($event)"
    @pointerleave="magnetic && leave()"
  >
    <svg v-if="chat" class="size-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v11H8l-4 4z" /></svg>
    <slot />
    <svg v-if="arrow" class="size-4 transition-transform duration-base group-hover:translate-x-1 rtl:-scale-x-100 rtl:group-hover:-translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
  </component>
</template>
