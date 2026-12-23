<script setup lang="ts">
/** The numbered pin that ties a spot in a product picture to the point with the same number under it. */
defineProps<{ n: number }>()
</script>

<template>
  <span
    class="grid size-6 flex-none place-items-center rounded-full bg-indigo text-[12.5px] font-bold text-white"
    dir="ltr"
    aria-hidden="true"
  >{{ n }}</span>
</template>
