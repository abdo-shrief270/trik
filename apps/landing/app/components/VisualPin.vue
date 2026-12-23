<script setup lang="ts">
/** The numbered pin that ties a spot in a product picture to the point with the same number under it. */
defineProps<{ n: number; float?: boolean }>()
</script>

<template>
  <span
    class="grid flex-none place-items-center rounded-full bg-indigo font-bold text-white"
    :class="float ? 'absolute z-10 size-7 text-[14px] shadow-[0_0_0_4px_var(--trik-surface-card),var(--trik-shadow-2)]' : 'size-6 text-[12.5px]'"
    dir="ltr"
    aria-hidden="true"
  >{{ n }}</span>
</template>
