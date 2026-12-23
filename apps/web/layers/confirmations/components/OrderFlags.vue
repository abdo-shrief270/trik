<script setup lang="ts">
import type { components } from '~/types/api'
import { powerupFlags } from '../utils/board'

/** Held, deposit and check chips of an order (#190, #191, #198): on board rows, the drawer and the order page. */
const props = defineProps<{ order: components['schemas']['Order'] | null | undefined }>()
const { t, locale } = useI18n()
const TONE = { warning: 'warn', danger: 'bad', info: 'info', success: 'ok', neutral: 'mute' } as const
const flags = computed(() => powerupFlags(props.order, (m) => formatMoney(m, locale.value)))
</script>

<template>
  <span v-if="flags.length" class="inline-flex flex-wrap gap-1">
    <UiChip v-for="f in flags" :key="f.key" :tone="TONE[f.tone]"><bdi>{{ t(f.key, f.params ?? {}) }}</bdi></UiChip>
  </span>
</template>
