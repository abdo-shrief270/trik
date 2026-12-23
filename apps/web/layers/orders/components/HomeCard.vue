<script setup lang="ts">
/** A card of Home's end column (profit, cost, the team): it leans a little toward a mouse pointer, and nothing else moves. */
defineProps<{ title: string }>()
const card = ref<HTMLElement | null>(null)
useTilt(card)
const id = useId()
</script>

<template>
  <section ref="card" class="ui-tilt rounded-card border border-line bg-surface p-4" :aria-labelledby="id">
    <div class="flex items-center justify-between gap-3">
      <h2 :id="id" class="text-title font-semibold">{{ title }}</h2>
      <slot name="end" />
    </div>
    <slot />
  </section>
</template>
