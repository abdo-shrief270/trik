<script setup lang="ts">
/**
 * One card of the end panel: a title with something at its end (a chip, a link), then the content.
 *
 *   <UiEndPanelSection :title="t('order.delivery')">
 *     <template #end><UiChip tone="ok" icon="check">{{ t('order.addressConfidence', { n }) }}</UiChip></template>
 *     …
 *   </UiEndPanelSection>
 *
 * `to` turns the whole card into one row that opens a page (a chevron at its end): "Shipping · Bosta ›".
 */
import type { PropType } from 'vue'
import type { RouteLocationRaw } from 'vue-router'

defineProps({
  title: { type: String, required: true },
  to: { type: [String, Object] as PropType<RouteLocationRaw>, default: undefined },
  level: { type: Number as PropType<3 | 4>, default: 3 },
})
const id = useId()
const NuxtLink = resolveComponent('NuxtLink')
</script>

<template>
  <component :is="to ? NuxtLink : 'section'" :to="to" class="block rounded-card border border-line bg-surface px-3 py-2.5" :class="to ? 'transition-colors duration-fast hover:bg-surface-hover' : ''" :aria-labelledby="to ? undefined : id">
    <div class="flex items-center justify-between gap-2">
      <component :is="`h${level}`" :id="id" class="min-w-0 truncate text-body font-semibold">{{ title }}</component>
      <span v-if="$slots.end || to" class="flex shrink-0 items-center gap-2 text-caption text-muted"><slot name="end" /><UiIcon v-if="to" name="chevronRight" :size="14" /></span>
    </div>
    <div v-if="$slots.default" class="mt-2"><slot /></div>
  </component>
</template>
