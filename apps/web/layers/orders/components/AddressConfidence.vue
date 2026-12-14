<script setup lang="ts">
import { CONFIDENCE_TONE, addressConfidence, type ScoredAddress } from '../utils/address'

/**
 * How sure Trik is about a delivery address (0–100, from the normaliser's `address.check`). As a badge (lists, the
 * board), or with `detail` the score, the seller's line and what was read (the order page, the board drawer).
 * Renders nothing until the address is scored. The level is always written out, never colour alone.
 */
const props = defineProps<{ address: ScoredAddress | null | undefined; detail?: boolean }>()
const { t, locale } = useI18n()
const c = computed(() => addressConfidence(props.address))
const barClass = { low: 'bg-warning', fair: 'bg-muted', good: 'bg-success' } as const
</script>

<template>
  <section v-if="c && detail" :aria-label="t('orders.confidence.title')">
      <div class="flex items-center justify-between gap-3">
        <h3 class="flex items-center gap-1 text-sm font-semibold text-muted">
          {{ t('orders.confidence.title') }}
          <UiHelp :title="t('orders.confidence.title')" :text="t('orders.confidence.help', { n: c.lowBelow })" :href="helpUrl('address-reading', locale)" />
        </h3>
        <UiBadge :tone="CONFIDENCE_TONE[c.level]">{{ t(`orders.confidence.level.${c.level}`) }}</UiBadge>
      </div>
      <div class="mt-2 flex items-center gap-3">
        <span class="text-2xl font-bold tabular-nums">{{ c.score }}</span>
        <div class="h-2 flex-1 overflow-hidden rounded-chip bg-paper" role="meter" :aria-valuenow="c.score" aria-valuemin="0" aria-valuemax="100" :aria-label="t('orders.confidence.title')">
          <div class="h-full rounded-chip" :class="barClass[c.level]" :style="{ width: `${c.score}%` }" />
        </div>
      </div>
      <p class="mt-1 text-sm text-muted">{{ t(c.level === 'low' ? 'orders.confidence.below' : 'orders.confidence.above', { n: c.lowBelow }) }}</p>
      <ul v-if="c.reasons.length" class="mt-3 space-y-1.5 text-sm">
        <li v-for="r in c.reasons" :key="r.code" class="flex items-start justify-between gap-3">
          <span><bdi>{{ (locale === 'ar' ? r.ar : r.en) || r.code }}</bdi></span>
          <span class="shrink-0 font-semibold tabular-nums" :class="(r.points ?? 0) < 0 ? 'text-danger' : 'text-success'" dir="ltr">{{ (r.points ?? 0) > 0 ? '+' : '' }}{{ r.points }}</span>
        </li>
      </ul>
  </section>
  <UiBadge v-else-if="c" :tone="CONFIDENCE_TONE[c.level]">{{ t('orders.confidence.short', { n: c.score }) }} · {{ t(`orders.confidence.level.${c.level}`) }}</UiBadge>
</template>
