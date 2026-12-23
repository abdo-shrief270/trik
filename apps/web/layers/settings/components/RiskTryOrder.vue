<script setup lang="ts">
import type { components } from '~/types/api'
import { isRiskRule, rescore, signed, type RiskWeights } from '../utils/risk'

/**
 * S15, "Try it on an order": one of the recent orders with the points being edited, before anything is saved. The
 * order's own reasons (GET /orders/{order}/risk) say which rules it met; only their points change here.
 */
const props = defineProps<{ saved: RiskWeights; weights: RiskWeights; threshold: number }>()
const { t, locale } = useI18n()
const session = useSessionStore()
type Order = components['schemas']['Order']

const { data: orders, status } = useAsyncData(
  () => `risk-try-orders:${session.workspaceId}`,
  async () => {
    try {
      const rows = (await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { per_page: 25 } as never } }))).data ?? []
      return rows.filter((o: Order) => typeof o.risk_score === 'number')
    } catch { return [] }
  },
  { default: () => [] as Order[], watch: [() => session.workspaceId] },
)
const picked = ref('')
watch(orders, (list) => { if (!list.some((o) => o.id === picked.value)) picked.value = list[0]?.id ?? '' }, { immediate: true })
const options = computed(() => orders.value.map((o) => ({ value: o.id ?? '', label: [`#${String(o.number ?? '').replace(/^#/, '')}`, formatMoney(o.total, locale.value)].filter(Boolean).join(' · ') })))

const { data: risk, status: riskStatus } = useAsyncData(
  () => `risk-try:${picked.value}`,
  async () => {
    if (!picked.value) return null
    try { return (await call(useApi().GET('/orders/{order}/risk', { params: { ...inWorkspace(), path: { order: picked.value } } }))).data ?? null } catch { return null }
  },
  { watch: [picked] },
)
const result = computed(() => (risk.value ? rescore(risk.value.reasons, props.saved, props.weights) : null))
const flagged = computed(() => !!result.value && result.value.score >= props.threshold)
const reasonText = (r: { code: string; text?: { ar: string; en: string } }) => (r.text ? (locale.value === 'ar' ? r.text.ar : r.text.en) : isRiskRule(r.code) ? t(`risk.rule_.${r.code}.label`) : r.code)
</script>

<template>
  <SettingsCard :title="t('riskPage.try')" padded>
    <UiSkeleton v-if="status === 'pending'" class="h-24" />
    <p v-else-if="!orders.length" class="text-caption text-muted">{{ t('riskPage.noOrders') }}</p>
    <template v-else>
      <UiSelect v-model="picked" :label="t('riskPage.order')" hide-label :options="options" />
      <UiSkeleton v-if="riskStatus === 'pending' && !risk" class="mt-3 h-20" />
      <div v-else-if="result && risk" class="mt-3" data-risk-try>
        <div class="flex items-center gap-2.5">
          <span class="text-h1 font-bold tabular-nums" :class="flagged ? 'text-danger' : ''" aria-live="polite">{{ result.score }}</span>
          <span class="min-w-0 flex-1 text-caption text-muted">{{ risk.score === result.score ? t('riskPage.of100') : t('riskPage.was', { n: risk.score }) }}</span>
          <UiChip :tone="flagged ? 'bad' : 'ok'">{{ t(flagged ? 'riskPage.flagged' : 'riskPage.notFlagged') }}</UiChip>
        </div>
        <div class="mt-2 h-1 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><div class="h-full rounded-pill transition-[width] duration-base" :class="flagged ? 'bg-danger' : 'bg-success'" :style="{ width: `${result.score}%` }" /></div>
        <ul class="mt-3 divide-y divide-line-soft text-caption">
          <li v-for="r in result.reasons" :key="r.code" class="flex items-baseline justify-between gap-3 py-1.5"><bdi class="min-w-0">{{ reasonText(r) }}</bdi><span class="shrink-0 font-semibold tabular-nums" :class="r.points > 0 ? 'text-danger' : 'text-success'" dir="ltr">{{ signed(r.points) }}</span></li>
        </ul>
        <p v-if="result.unknown.length" class="mt-2 text-caption text-muted">{{ t('riskPage.unknown', { rules: result.unknown.map((r) => t(`risk.rule_.${r}.label`)).join(locale === 'ar' ? '، ' : ', ') }) }}</p>
      </div>
      <p v-else class="mt-3 text-caption text-muted">{{ t('riskPage.notScored') }}</p>
    </template>
  </SettingsCard>
</template>
