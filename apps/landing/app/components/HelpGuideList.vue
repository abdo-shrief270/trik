<script setup lang="ts">
import type { GuideMeta } from '~~/modules/help/types'

/** The guides of one topic, one row each. */
defineProps<{ guides: GuideMeta[] }>()
const { guideLink } = useHelp()
</script>

<template>
  <ul class="border-t border-line">
    <li v-for="g in guides" :key="g.slug" class="border-b border-line max-sm:last:border-b-0">
      <NuxtLink :to="guideLink(g.slug)" class="flex min-h-11 items-center justify-between gap-3 py-2 text-[16px] font-medium text-text transition-colors hover:text-indigo">
        {{ g.title }}
        <svg class="size-4 flex-none text-muted rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
      </NuxtLink>
    </li>
  </ul>
</template>
