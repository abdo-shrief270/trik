<script setup lang="ts">
import { computed } from 'vue'
import { dayLabel, percent } from '../../shared/i18n'
import { type DayCounts, dayState, uptime } from '../../shared/status'
import { store, t } from '../state'

/**
 * 90 days, oldest first; in Arabic they run right (90 days ago) to left (today), as the reader reads. A phone shows
 * the last 30 (CSS hides the rest), and says so. Each bar says its day, its state in words and its uptime.
 */
const props = defineProps<{ days: string[]; counts: (DayCounts | null)[]; total: number | null; name: string }>()

const bars = computed(() => props.days.map((day, i) => {
  const c = props.counts[i] ?? null
  const u = c ? uptime(c) : null
  const state = dayState(c) ?? 'none'
  const label = dayLabel(day, store.lang)
  return { day, state, tip: u === null ? t('dayTip', { day: label, state: t('state.none') }) : t('dayTipUptime', { day: label, state: t(`state.${state}`), uptime: t('uptime', { n: percent(u) }) }) }
}))
const total = computed(() => percent(props.total))
</script>

<template>
  <div class="bars-wrap">
    <div class="bars" role="img" :aria-label="`${name}: ${t('uptimeOver', { n: total, days: days.length })}`"><i v-for="b in bars" :key="b.day" :class="`b b-${b.state}`" :title="b.tip" /></div>
    <div class="small muted bars-l" aria-hidden="true">
      <span><span class="d90">{{ t('daysAgo', { n: days.length }) }}</span><span class="d30">{{ t('daysAgo', { n: Math.min(30, days.length) }) }}</span></span>
      <span><span class="d90">{{ t('uptime', { n: total }) }}</span><span class="d30">{{ t('uptimeOver', { n: total, days: days.length }) }}</span></span>
      <span>{{ t('today') }}</span>
    </div>
  </div>
</template>
