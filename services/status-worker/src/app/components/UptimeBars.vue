<script setup lang="ts">
import { computed } from 'vue'
import { type DayCounts, dayState, uptime } from '../../shared/status'
import { store, t } from '../state'

/** 90 days, oldest first; in Arabic they run right (90 days ago) to left (today), as the reader reads. */
const props = defineProps<{ days: string[]; counts: (DayCounts | null)[]; total: number | null; name: string }>()

const bars = computed(() => props.days.map((day, i) => {
  const c = props.counts[i] ?? null
  const u = c ? uptime(c) : null
  const state = dayState(c)
  return { day, state: state ?? 'none', tip: t('dayTip', { day, uptime: u === null ? t('noData') : `${(u * 100).toFixed(2)}%` }) }
}))
const percent = computed(() => (props.total === null ? '–' : (Math.floor(props.total * 10000) / 100).toFixed(2)))
</script>

<template>
  <div class="bars-wrap">
    <div class="bars" role="img" :aria-label="`${name}: ${t('uptime', { n: percent })}`">
      <span v-for="b in bars" :key="b.day" class="bar" :class="`bar-${b.state}`" :title="b.tip" />
    </div>
    <div class="bars-legend" aria-hidden="true">
      <span>{{ t('daysAgo') }}</span>
      <span class="muted">{{ t('uptime', { n: store.lang === 'ar' ? percent.replace('.', '٫') : percent }) }}</span>
      <span>{{ t('today') }}</span>
    </div>
  </div>
</template>
