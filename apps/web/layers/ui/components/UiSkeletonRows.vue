<script setup lang="ts">
/**
 * Skeletons with the shape of what is loading (M1), so nothing jumps when the data lands. The shell, the page
 * title, the filters and the table headings are real from the first frame: only data is a skeleton.
 *
 *   <UiSkeletonRows v-if="waiting" shape="list" :rows="6" />
 *
 * Shapes: `list` (avatar, two lines, a time: the inbox, contacts, the call queue), `table` (cells of a row: inside
 * your own table; UiTable has its own), `cards` (KPI cards in a row), `lines` (a paragraph, a panel), `chat`
 * (bubbles on both sides). Show it only after 300 ms (`useDelayedLoading`), and put `aria-busy` on the region.
 */
withDefaults(defineProps<{ shape?: 'list' | 'table' | 'cards' | 'lines' | 'chat'; rows?: number; columns?: number }>(), { shape: 'list', rows: 5, columns: 4 })
const widths = ['w-40', 'w-28', 'w-36', 'w-24', 'w-32']
</script>

<template>
  <div aria-hidden="true">
    <template v-if="shape === 'list'">
      <div v-for="r in rows" :key="r" class="flex items-center gap-3 border-b border-line-soft px-4 py-3 last:border-0">
        <UiSkeleton class="size-[34px] shrink-0 rounded-pill" />
        <div class="min-w-0 flex-1"><UiSkeleton class="h-3.5" :class="widths[r % widths.length]" /><UiSkeleton class="mt-2 h-3 w-3/4 max-w-56" /></div>
        <UiSkeleton class="h-3 w-9" />
      </div>
    </template>
    <template v-else-if="shape === 'table'">
      <div v-for="r in rows" :key="r" class="flex items-center gap-6 border-b border-line-soft px-4 py-3 last:border-0">
        <UiSkeleton v-for="c in columns" :key="c" class="h-3.5" :class="c === 1 ? 'w-16' : c === 2 ? 'w-40 flex-1' : 'w-20'" />
      </div>
    </template>
    <div v-else-if="shape === 'cards'" class="grid grid-cols-2 gap-3 md:grid-cols-4">
      <div v-for="r in rows" :key="r" class="rounded-card border border-line bg-surface px-4 py-3.5"><UiSkeleton class="h-3 w-24" /><UiSkeleton class="mt-2.5 h-6 w-14" /><UiSkeleton class="mt-2.5 h-3 w-28" /></div>
    </div>
    <div v-else-if="shape === 'chat'" class="flex flex-col gap-3 p-4">
      <div v-for="r in rows" :key="r" class="flex" :class="r % 2 ? '' : 'justify-end'"><UiSkeleton class="h-12 rounded-card" :class="r % 2 ? 'w-64 max-w-[70%]' : 'w-52 max-w-[60%]'" /></div>
    </div>
    <div v-else class="flex flex-col gap-2.5">
      <UiSkeleton v-for="r in rows" :key="r" class="h-3.5" :class="r === rows ? 'w-2/5' : r % 2 ? 'w-full' : 'w-4/5'" />
    </div>
  </div>
</template>
