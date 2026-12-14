<script setup lang="ts" generic="T extends { id: string }">
/**
 * The list that opens above the reply box while typing `@` (team members) or `/` (quick replies). The keyboard stays
 * in the text box: it owns the arrow keys, Enter and Esc, and points at the current option with
 * `aria-activedescendant` (`optionId`). A click picks without taking focus from the box.
 */
const props = defineProps<{ id: string; label: string; items: T[]; active: number; loading?: boolean; empty?: string }>()
const emit = defineEmits<{ pick: [T]; hover: [number] }>()
const list = ref<HTMLElement | null>(null)
watch(() => props.active, async () => {
  await nextTick()
  list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' })
})
</script>

<template>
  <div class="absolute start-0 bottom-full z-menu mb-2 w-full max-w-md rounded-xl border border-line bg-surface p-1.5 shadow-2">
    <p class="px-3 pt-1 pb-1.5 text-caption font-semibold text-muted">{{ label }}</p>
    <p v-if="loading && !items.length" class="flex items-center gap-2 px-3 py-2 text-sm text-muted"><UiSpinner class="!size-4" />{{ $t('ui.loading') }}</p>
    <p v-else-if="!items.length" class="px-3 py-2 text-sm text-muted">{{ empty }}</p>
    <ul v-else :id="id" ref="list" role="listbox" :aria-label="label" class="max-h-64 overflow-y-auto">
      <li
        v-for="(item, i) in items"
        :id="`${id}-${i}`"
        :key="item.id"
        role="option"
        :aria-selected="i === active"
        class="flex cursor-pointer items-center gap-3 rounded-lg px-3 py-2"
        :class="i === active ? 'bg-indigo-soft' : 'hover:bg-paper'"
        @mousedown.prevent="emit('pick', item)"
        @mousemove="i !== active && emit('hover', i)"
      >
        <slot :item="item" />
      </li>
    </ul>
  </div>
</template>
