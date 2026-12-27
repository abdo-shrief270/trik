<script lang="ts">
export interface FilterChip { id: string; label: string; count?: number | string }
</script>

<script setup lang="ts">
/**
 * A row of filter chips that scrolls sideways on phones (faded edges). Two uses:
 *
 * Quick filters: chips toggle. One value by default, several with `multiple`.
 *
 *   <UiFilterChips v-model="status" :label="t('orders.status')" :chips="[{ id: 'all', label: t('x.all'), count: 42 }, …]" />
 *   <UiFilterChips v-model="channels" multiple :label="t('x.channels')" :chips="channelChips" />
 *
 * Applied filters: with `removable`, every chip is a filter that is on; clicking it removes it, and `clearable`
 * adds "Clear filters".
 *
 *   <UiFilterChips removable clearable :label="t('x.applied')" :chips="applied" @remove="drop" @clear="reset" />
 *
 * Chips are toggle buttons (`aria-pressed`) in a labelled group; counts use Western digits. A filter that opens a
 * menu or a picker ("Last 30 days ▾", "Store: All ▾") is a UiFilterChip.
 */
const props = withDefaults(defineProps<{ chips: FilterChip[]; label: string; multiple?: boolean; removable?: boolean; clearable?: boolean; wrap?: boolean }>(), {
  multiple: false,
  removable: false,
  clearable: false,
  wrap: false,
})
const emit = defineEmits<{ remove: [id: string]; clear: [] }>()
const model = defineModel<string | string[]>()
const { t, locale } = useI18n()
const scroller = ref<HTMLElement | null>(null)
const { edges } = useOverflowFade(scroller)

const isOn = (id: string) => (props.removable ? true : Array.isArray(model.value) ? model.value.includes(id) : model.value === id)
function press(id: string) {
  if (props.removable) return emit('remove', id)
  if (props.multiple) model.value = toggleOne(Array.isArray(model.value) ? model.value : [], id)
  else model.value = id
}
</script>

<template>
  <div
    ref="scroller"
    role="group"
    :aria-label="label"
    class="flex items-center gap-2"
    :class="wrap ? 'flex-wrap' : 'fade-edges overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden'"
    :data-fade-left="edges.left || undefined"
    :data-fade-right="edges.right || undefined"
  >
    <button
      v-for="chip in chips"
      :key="chip.id"
      type="button"
      class="relative inline-flex h-7 shrink-0 items-center gap-1.5 rounded-control border px-2.5 text-caption whitespace-nowrap transition-colors duration-fast hit-44 focus-visible:-outline-offset-2 max-md:h-9"
      :class="isOn(chip.id) ? 'border-indigo-soft bg-indigo-soft font-medium text-indigo-strong' : 'border-outline bg-surface text-ink hover:bg-surface-hover'"
      :aria-pressed="removable ? undefined : isOn(chip.id)"
      :aria-label="removable ? t('ui.filters.remove', { label: chip.label }) : undefined"
      @click="press(chip.id)"
    >
      {{ chip.label }}
      <span v-if="chip.count !== undefined" class="tabular-nums" :class="isOn(chip.id) ? '' : 'text-muted'"><span class="sr-only">{{ t('ui.count') }}: </span>{{ countText(chip.count, locale) }}</span>
      <UiIcon v-if="removable" name="x" :size="12" />
    </button>
    <button v-if="clearable && chips.length" type="button" class="relative h-7 shrink-0 rounded-control px-1.5 text-caption font-medium text-indigo hit-44 hover:underline" @click="emit('clear')">
      {{ t('ui.filters.clear') }}
    </button>
  </div>
</template>
