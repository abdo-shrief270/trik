<script setup lang="ts">
import type { components } from '~/types/api'
import { bpToPercent, monthElapsed, scoreTone } from '../utils/team'

/** An agent's own page (W29): their target and commission this month, the reviews of their conversations, coaching notes and time in the app. */
type Target = components['schemas']['AgentTarget']
type Review = components['schemas']['QualityReview']
const { t, num, money, locale } = useReportText()
const { timeZone } = useWorkspaceSettings()
const target = useReport<Target>('my-target', () => useApi().GET('/team/me/targets', { params: { ...inWorkspace(), query: {} } }))
const row = computed(() => target.data.value)
const elapsed = computed(() => (row.value ? monthElapsed(row.value.month, todayIn(timeZone.value)).share : 0))
const reviews = ref<Review[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
async function load(older = false) {
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/team/me/quality-reviews', { params: { ...inWorkspace(), query: { per_page: 10, ...(older && next.value ? { before: next.value } : {}) } } }))
    reviews.value = older ? [...reviews.value, ...res.data] : res.data
    next.value = res.meta.next_before
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
const session = useSessionStore()
watch(() => session.workspaceId, () => void load(), { immediate: true })
const bars = computed(() => {
  const r = row.value
  if (!r) return []
  const m = (v: number | null) => (v === null ? null : money(v, r.currency))
  const n = (v: number | null) => (v === null ? null : num(v))
  return [
    { label: t('reports.targets.confirmed'), value: n(r.results?.confirmed_orders ?? null) ?? '–', target: n(r.targets.confirmed_orders), progress: r.progress?.confirmed_orders ?? null },
    { label: t('reports.targets.delivered'), value: n(r.results?.delivered_orders ?? null) ?? '–', target: n(r.targets.delivered_orders), progress: r.progress?.delivered_orders ?? null },
    { label: t('reports.targets.value'), value: m(r.results?.delivered_value ?? null) ?? '–', target: m(r.targets.delivered_value), progress: r.progress?.delivered_value ?? null },
  ]
})
const rule = computed(() => { const c = row.value?.commission; return c ? [c.per_delivered ? t('reports.targets.rulePer', { v: money(c.per_delivered, row.value!.currency) }) : '', c.rate_bp ? t('reports.targets.ruleRate', { p: bpToPercent(c.rate_bp) }) : ''].filter(Boolean).join(' + ') || t('reports.targets.noRule') : '' })
</script>

<template>
  <div class="grid items-start gap-4 lg:grid-cols-2">
    <div class="space-y-4">
      <ReportBody :report="target">
        <UiCard v-if="row" :title="t('reports.targets.mine')">
          <p><bdi class="font-display text-kpi font-bold">{{ money(row.commission.amount, row.currency) }}</bdi> <span class="text-caption text-muted">{{ t('reports.targets.earned') }} · {{ rule }}</span></p>
          <div class="mt-3 space-y-3"><TargetBar v-for="b in bars" :key="b.label" show-label v-bind="b" :elapsed="elapsed" /></div>
          <p class="mt-3 text-caption text-muted">{{ t('reports.targets.note') }}</p>
        </UiCard>
      </ReportBody>
      <AppTime />
    </div>
    <div class="space-y-4">
      <UiCard :title="t('reports.quality.mine')" :description="t('reports.quality.newest')">
        <UiSkeletonRows v-if="loading && !reviews.length" shape="list" />
        <p v-else-if="failed" class="text-danger">{{ t('errors.generic') }} <button type="button" class="relative text-indigo hit-44" @click="load()">{{ t('inbox.retry') }}</button></p>
        <p v-else-if="!reviews.length" class="text-muted">{{ t('reports.quality.noneMine') }}</p>
        <ul class="divide-y divide-line-soft"><li v-for="r in reviews" :key="r.id" class="flex items-start justify-between gap-3 py-2.5"><div class="min-w-0"><p class="text-caption text-muted">{{ formatDate(r.created_at, locale) }}</p><p class="break-words" dir="auto">{{ r.comment ?? t('reports.quality.noComment') }}</p><NuxtLink v-if="r.conversation_id" :to="{ path: '/inbox', query: { c: r.conversation_id } }" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('reports.quality.openChat') }}</NuxtLink></div><UiChip :tone="scoreTone(r.score)">{{ num(r.score) }}</UiChip></li></ul>
        <UiButton v-if="next" size="sm" variant="ghost" class="!text-indigo" :loading="loading" @click="load(true)">{{ t('reports.quality.older') }}</UiButton>
      </UiCard>
      <CoachingNotes />
    </div>
  </div>
</template>
