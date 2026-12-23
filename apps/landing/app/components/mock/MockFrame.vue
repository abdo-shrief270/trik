<script setup lang="ts">
/**
 * A product screen drawn in HTML for the feature pages (from 1024 px; a phone gets the compact card instead): the
 * icon rail, an optional side panel (from 1200 px, as in the app) and the screen. It is one picture for assistive
 * technology (`role="img"` with a name), and nothing in it can be focused or clicked.
 */
defineProps<{ label: string; active: 'chat' | 'board' | 'orders' }>()
const RAIL = ['home', 'chat', 'board', 'orders', 'people', 'bolt', 'chart'] as const
</script>

<template>
  <div role="img" :aria-label="label" class="card flex h-[720px] overflow-hidden text-[13.5px] leading-normal shadow-3 select-none">
    <div class="flex w-[60px] flex-none flex-col items-center gap-1 border-e border-line bg-surface-page py-3.5">
      <BrandMark tone="tile" :size="28" class="mb-3" />
      <span v-for="i in RAIL" :key="i" class="grid size-10 place-items-center rounded-card" :class="i === active ? 'bg-indigo-soft text-indigo' : 'text-muted'"><MockIcon :name="i" class="!size-[18px]" /></span>
    </div>
    <div v-if="$slots.side" class="hidden w-[208px] flex-none overflow-hidden border-e border-line bg-surface-page px-2.5 py-3.5 desk:block"><slot name="side" /></div>
    <div class="relative min-w-0 flex-1 overflow-hidden"><slot /></div>
  </div>
</template>
