<script setup lang="ts">
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

/**
 * One row of a UiMenu: an icon, the words, and at the end a key cap, a tick or a count. A link with `to` or `href`
 * (an outside link opens in a new tab), else a button. `tone="danger"` for the destructive row, after a divider
 * (UiMenuDivider). `checked` draws a tick at the end (a choice among several: a status, a sort).
 *
 *   <UiMenuItem icon="edit" keys="E" @click="close(); edit()">{{ t('order.edit') }}</UiMenuItem>
 *   <UiMenuDivider />
 *   <UiMenuItem icon="x" tone="danger" @click="close(); cancel()">{{ t('order.cancel') }}</UiMenuItem>
 *
 * Slots: default (the words), `hint` (a muted second part after the words), `end`.
 */
const props = defineProps({
  icon: { type: String as PropType<IconName>, default: undefined },
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  href: { type: String, default: undefined },
  tone: { type: String as PropType<'default' | 'danger'>, default: 'default' },
  keys: { type: String, default: undefined },
  checked: { type: Boolean, default: undefined },
  disabled: { type: Boolean, default: false },
})
const { t } = useI18n()
const NuxtLink = resolveComponent('NuxtLink')
// a disabled link is drawn as a disabled button: a link has no disabled state of its own
const kind = computed(() => (props.disabled ? 'button' : props.to ? 'link' : props.href ? 'outside' : 'button'))
</script>

<template>
  <component
    :is="kind === 'link' ? NuxtLink : kind === 'outside' ? 'a' : 'button'"
    :to="kind === 'link' ? to : undefined"
    :href="kind === 'outside' ? href : undefined"
    :target="kind === 'outside' ? '_blank' : undefined"
    :rel="kind === 'outside' ? 'noopener' : undefined"
    :type="kind === 'button' ? 'button' : undefined"
    :role="checked === undefined ? 'menuitem' : 'menuitemradio'"
    :aria-checked="checked"
    :disabled="disabled || undefined"
    class="flex min-h-8 w-full items-center gap-2.5 rounded-control px-2.5 py-1.5 text-start transition-colors duration-fast focus:outline-none disabled:cursor-not-allowed disabled:opacity-55 max-md:min-h-11"
    :class="tone === 'danger' ? 'text-danger hover:bg-danger-bg focus:bg-danger-bg' : 'text-ink hover:bg-surface-hover focus:bg-surface-hover'"
  >
    <slot name="icon"><UiIcon v-if="icon" :name="icon" :size="16" :class="tone === 'danger' ? '' : 'text-muted'" /></slot>
    <span class="min-w-0 flex-1"><slot /><span v-if="$slots.hint" class="text-caption text-muted"> · <slot name="hint" /></span></span>
    <slot name="end">
      <UiIcon v-if="checked" name="check" :size="16" class="text-indigo" />
      <UiKbd v-else-if="keys">{{ keys }}</UiKbd>
      <template v-else-if="href"><UiIcon name="externalLink" :size="12" class="text-muted" /><span class="sr-only">{{ t('ui.newTab') }}</span></template>
    </slot>
  </component>
</template>
