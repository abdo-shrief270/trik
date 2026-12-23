<script setup lang="ts">
import { type IconName, ICONS } from '../../shared/icons'

/** An inline icon: decoration only (the words next to it say the same). `flip` mirrors arrows in Arabic. */
defineProps<{ name: IconName; size: number; flip?: boolean }>()
</script>

<template>
  <svg aria-hidden="true" :class="flip ? 'ic flip' : 'ic'" :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path v-for="d in ICONS[name]" :key="d" :d="d" /></svg>
</template>
