<script setup lang="ts">
import { handoffGroups, periodBefore } from '../utils/ai'

/** S20, results (#265): what the agent did in a period, beside the period before it. */
const emit = defineEmits<{ review: []; actions: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const today = todayIn('UTC')
const back = (n: number) => new Date(Date.parse(`${today}T00:00:00Z`) - n * 86_400_000).toISOString().slice(0, 10)
const range = ref<{ from: string; to: string } | null>({ from: back(29), to: today })
const { data, status, error, refresh } = useAsyncData(
  () => `ai-results:${session.workspaceId}:${range.value?.from}:${range.value?.to}`,
  async () => {
    if (!range.value) return null
    const read = async (query: { from: string; to: string }) => (await call(useApi().GET('/ai/results', { params: { ...inWorkspace(), query } }))).data
    const [now, before] = await Promise.all([read(range.value), read(periodBefore(range.value.from, range.value.to)).catch(() => null)])
    return { now, before }
  },
  { watch: [range, () => session.workspaceId] },
)
const n = (v: number | undefined) => formatNumber(v ?? 0, locale.value)
const change = (now?: number | null, before?: number | null) => (data.value?.before && now != null && before != null ? (now === before ? '0' : `${now > before ? '+' : '−'}${n(Math.abs(now - before))}`) : '')
const rows = computed(() => {
  const r = data.value?.now
  const b = data.value?.before
  if (!r) return []
  const points = r.resolution_rate != null && b?.resolution_rate != null ? Math.round((r.resolution_rate - b.resolution_rate) * 100) : null
  const orders = [['confirmed', r.orders_confirmed, b?.orders_confirmed], ['created', r.orders_created, b?.orders_created], ['edited', r.orders_edited, b?.orders_edited], ['cancelled', r.orders_cancelled, b?.orders_cancelled]] as const
  const reviews = r.reviews ?? {}
  return [
    { label: t('ai.results.conversations'), value: n(r.conversations), note: change(r.conversations, b?.conversations), good: (r.conversations ?? 0) > (b?.conversations ?? Infinity) },
    { label: t('ai.results.resolved'), value: `${n(r.resolved)}${r.resolution_rate != null ? ` · ${formatPercent(r.resolution_rate, locale.value, 0)}` : ''}`, note: points === null ? '' : t('ai.results.points', { n: `${points > 0 ? '+' : points < 0 ? '−' : ''}${Math.abs(points)}` }), good: (points ?? 0) > 0 },
    { label: t('ai.results.handoffs'), value: n(r.handoffs), note: handoffGroups(r.handoff_reasons).map((g) => `${t(`ai.results.reasons.${g.group}`)} ${n(g.count)}`).join(' · ') },
    ...orders.filter(([k, now]) => k === 'confirmed' || now).map(([k, now, was]) => ({ label: t(`ai.results.orders.${k}`), value: n(now), note: change(now, was) })),
    { label: t('ai.results.reviewed'), value: n((reviews.approved ?? 0) + (reviews.corrected ?? 0) + (reviews.rejected ?? 0)), note: t('ai.results.reviewSplit', { approved: n(reviews.approved), corrected: n(reviews.corrected), rejected: n(reviews.rejected) }) },
    { label: t('ai.results.saved'), value: formatDuration(r.minutes_saved ?? 0, locale.value, { h: t('ai.results.h'), min: t('ai.results.min') }), note: t('ai.results.savedNote') },
  ]
})
</script>

<template>
  <SettingsCard id="results" :title="t('ai.results.title')">
    <template #actions><UiDateRange v-model="range" :label="t('reports.periodLabel')" :today="today" :max="today" /></template>
    <div v-if="status === 'pending' && !data" class="p-4"><UiSkeletonRows :rows="5" /></div>
    <UiErrorState v-else-if="error" compact :message="t('errors.generic')" @retry="refresh()" />
    <UiEmptyState v-else-if="!data?.now.conversations" compact :title="t('ai.results.empty')" :body="t('ai.results.emptyBody')" />
    <dl v-else class="divide-y divide-line-soft">
      <div v-for="r in rows" :key="r.label" class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4 gap-y-0.5 px-4 py-2.5 md:grid-cols-[minmax(0,1fr)_9rem_minmax(0,1fr)]">
        <dt>{{ r.label }}</dt><dd class="text-end font-semibold tabular-nums"><bdi>{{ r.value }}</bdi></dd><dd class="text-caption max-md:col-span-2" :class="'good' in r && r.good ? 'text-success' : 'text-muted'"><bdi>{{ r.note }}</bdi></dd>
      </div>
    </dl>
    <template #footer><span class="flex flex-wrap gap-2"><UiButton size="sm" variant="secondary" data-ai-review @click="emit('review')">{{ t('ai.review.open') }}</UiButton><UiButton size="sm" variant="ghost" @click="emit('actions')">{{ t('ai.actionsLog.open') }}</UiButton></span></template>
  </SettingsCard>
</template>
