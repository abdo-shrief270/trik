<script setup lang="ts">
import type { components } from '~/types/api'
import { powerupFlags } from '../utils/board'

/** Held, deposit and check chips of an order (#190, #191, #198): on board rows, the drawer and the order page. */
const props = defineProps<{ order: components['schemas']['Order'] | null | undefined }>()
const { t, locale } = useI18n()
const flags = computed(() => powerupFlags(props.order, (m) => formatMoney(m, locale.value)))
</script>

<template>
  <span v-if="flags.length" class="inline-flex flex-wrap gap-1">
    <UiBadge v-for="f in flags" :key="f.key" :tone="f.tone"><bdi>{{ t(f.key, f.params ?? {}) }}</bdi></UiBadge>
  </span>
</template>
