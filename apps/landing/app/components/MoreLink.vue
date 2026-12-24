<script setup lang="ts">
/** "Learn more →": a text link with the arrow that flips in Arabic. `about` finishes the sentence for screen readers. */
defineProps<{ to: string; about?: string }>()
</script>

<template>
  <NuxtLink :to="to" class="group relative inline-flex min-h-11 items-center gap-1.5 text-[15px] font-semibold text-indigo hover:underline">
    <span><slot /><span v-if="about" class="sr-only"> {{ about }}</span></span>
    <svg class="size-4 transition-transform duration-base group-hover:translate-x-1 rtl:-scale-x-100 rtl:group-hover:-translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
  </NuxtLink>
</template>
