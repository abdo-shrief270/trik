<script setup lang="ts">
import type { PropType } from 'vue'

/**
 * One filter in a filter bar: a chip that opens a menu or a picker ("Last 30 days ▾", "Store: All ▾"), shows what
 * is chosen ("Payment: 3"), and can be cleared. For a row of plain toggles use UiFilterChips.
 *
 *   <UiMenu :label="t('orders.store')">
 *     <template #trigger="{ toggle, attrs }">
 *       <UiFilterChip :label="t('orders.store')" :value="store?.name" v-bind="attrs" @click="toggle" @clear="store = null" />
 *     </template>
 *     …
 *   </UiMenu>
 *
 * - `label` alone: nothing chosen ("Governorate ▾"). With `value`: "Store: All" (`active` tints it when the value
 *   is a real filter, not the default). `count` instead of `value`: "Payment: 3".
 * - `clearable` (default when `active`): the chevron becomes an ✕ that emits `clear` and does not open the menu.
 * - `icon` before the label (a calendar for dates). `add`: the dashed-less "+ Add filter" look.
 * - Pass the menu trigger's attributes through (`v-bind="attrs"`): they land on the button.
 */
defineOptions({ inheritAttrs: false })
const props = defineProps({
  label: { type: String, required: true },
  value: { type: String as PropType<string | null>, default: undefined },
  count: { type: Number as PropType<number | null>, default: undefined },
  active: { type: Boolean, default: undefined },
  clearable: { type: Boolean, default: undefined },
  icon: { type: String as PropType<IconName>, default: undefined },
  add: { type: Boolean, default: false },
})
defineEmits<{ clear: [] }>()
const { t, locale } = useI18n()
const on = computed(() => props.active ?? (!!props.count || false))
const canClear = computed(() => props.clearable ?? on.value)
const shown = computed(() => (props.count ? formatNumber(props.count, locale.value) : props.value))
</script>

<template>
  <span class="relative inline-flex shrink-0">
    <button
      type="button"
      v-bind="$attrs"
      class="relative inline-flex h-7 items-center gap-1.5 rounded-control border ps-2.5 text-caption whitespace-nowrap transition-colors duration-fast hit-44 max-md:h-9"
      :class="[on ? 'border-indigo-soft bg-indigo-soft font-medium text-indigo-strong' : 'border-outline bg-surface text-ink hover:bg-surface-hover', canClear ? 'pe-7' : 'pe-2']"
    >
      <UiIcon v-if="add" name="plus" :size="14" /><UiIcon v-else-if="icon" :name="icon" :size="14" />
      <span>{{ label }}<template v-if="shown">: <bdi>{{ shown }}</bdi></template></span>
      <UiIcon v-if="!canClear && !add" name="chevronDown" :size="14" :class="on ? '' : 'text-muted'" />
    </button>
    <button v-if="canClear" type="button" class="absolute inset-y-0 end-0 grid w-7 place-items-center rounded-control text-indigo-strong hit-44 hover:bg-indigo/10" :aria-label="t('ui.filters.remove', { label })" @click="$emit('clear')">
      <UiIcon name="x" :size="12" />
    </button>
  </span>
</template>
