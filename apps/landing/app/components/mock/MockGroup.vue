<script setup lang="ts">
/** One group of links in a product picture's side panel. */
defineProps<{ title: string; items: { label: string; n?: number }[]; on?: number }>()
</script>

<template>
  <div class="mt-3.5 first:mt-0">
    <div class="flex items-center gap-1 px-2 pb-1 text-[12px] font-semibold text-muted"><MockIcon name="down" class="!size-3" />{{ title }}</div>
    <div v-for="(it, i) in items" :key="i" class="flex items-center gap-2 rounded-control px-2 py-1" :class="i === on ? 'bg-indigo-soft font-semibold text-indigo-strong' : ''">
      <span class="min-w-0 flex-1 truncate">{{ it.label }}</span>
      <span v-if="it.n !== undefined" class="text-caption" :class="i === on ? '' : 'text-muted'">{{ it.n }}</span>
    </div>
  </div>
</template>
