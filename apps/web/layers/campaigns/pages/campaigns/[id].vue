<script setup lang="ts">
import type { components } from '~/types/api'
import { formatLocalEstimate, formatUsd } from '../../../analytics/utils/reports'
import { fillBody, templateSupport } from '../../../inbox/utils/templates'
import type { Fact } from '../../components/CampaignFacts.vue'
import { campaignChip, canCancel, canCancelRemaining, draftFromCampaign, failureKey, funnel, partsState } from '../../utils/campaigns'

type Template = components['schemas']['Template']
type Result = components['schemas']['CampaignResult']

/**
 * One campaign (W32): what its state means, live counters, how far the messages got, its parts, what came back, why some
 * failed, and the message in the end panel. The numbers refresh by polling (`useCampaign`); nothing that changes on a
 * poll sits in a live region.
 */
const { t, locale } = useI18n()
const route = useRoute()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const { nameOf: segmentName } = useSegments()
const { byId: numberById } = useWhatsAppNumbers()
const tablet = useMediaQuery(FRAME_QUERY.tablet)

const id = computed(() => String(route.params.id))
const { campaign, loading, error, stalled, load, set } = useCampaign(id)
const { busy, cancel, cancelRest } = useCampaignCancel(set, load)
useHead({ title: () => `${campaign.value?.name ?? t('nav.campaigns')} · ${t('brand.name')}` })

const num = (n?: number | null) => (n == null ? '—' : formatNumber(n, locale.value))
const whenOf = useWhen()
const at = (iso?: string | null) => whenOf(iso, true)
const stats = computed(() => campaign.value?.stats ?? null)
const live = computed(() => campaign.value?.status === 'sending' || campaign.value?.status === 'scheduled')
const parts = computed(() => (campaign.value ? partsState(campaign.value) : null))
const who = computed(() => {
  const a = campaign.value?.audience
  return a ? segmentName(a.segment_id) ?? (a.segment_id ? t('campaigns.who.segment') : t(`campaigns.who.${a.purpose}`)) : ''
})

// ---- what came back (#144), where reports are on: asked once it started, and again when it ends ---------------------
const mayReport = computed(() => enabled('reports') && can('analytics.reports.view'))
const result = ref<Result | null>(null)
watch(() => [campaign.value?.id, campaign.value?.status, !!stats.value, mayReport.value] as const, async ([cid, , started, allowed], before) => {
  if (before?.[0] !== cid) result.value = null
  if (!cid || !started || !allowed) return
  try {
    const data = (await call(useApi().GET('/analytics/campaigns/{campaign}/results', { params: { ...inWorkspace(), path: { campaign: cid } } }))).data
    if (campaign.value?.id === cid) result.value = data
  } catch { /* the page works without it: the report has the full story and its own errors */ }
}, { immediate: true })
const resultRows = computed<Fact[]>(() => {
  const r = result.value
  if (!r) return []
  return [
    { key: 'orders', label: t('campaigns.results.orders'), value: num(r.orders), note: t('campaigns.results.within', { n: num(r.attribution_days) }, r.attribution_days) },
    { key: 'revenue', label: t('campaigns.results.revenue'), value: formatMoney({ amount: r.revenue_minor, currency: r.currency }, locale.value) },
    { key: 'cost', label: t('campaigns.results.cost'), value: formatUsd(r.cost_micros, locale.value), note: t('campaigns.results.about', { amount: formatLocalEstimate(r.local_estimate, locale.value) }) },
    ...(r.cost_per_order_micros === null ? [] : [{ key: 'per', label: t('campaigns.results.perOrder'), value: formatUsd(r.cost_per_order_micros, locale.value) }]),
    { key: 'out', label: t('campaigns.results.optedOut'), value: num(r.opted_out), tone: r.opted_out > 0 ? 'warning' : 'default' },
  ]
})

// sent → delivered → read, and replies when the report knows them; all as shares of everyone in the campaign
const steps = computed(() => {
  const total = stats.value?.total ?? 0
  const base = funnel(stats.value).map((s) => ({ ...s, id: s.id as string }))
  return result.value ? [...base, { id: 'replied', count: result.value.replied, share: total > 0 ? Math.min(1, result.value.replied / total) : null }] : base
})
const BAR: Record<string, string> = { sent: 'bg-indigo/45', delivered: 'bg-indigo/70', read: 'bg-indigo', replied: 'bg-indigo-strong' }

// ---- the message that goes out (best effort: needs the number's templates) ------------------------------------------
const message = ref<{ header: string | null; body: string; footer: string | null; buttons: string[] } | null>(null)
watch(() => [campaign.value?.id, campaign.value?.template.name], async () => {
  const c = campaign.value
  message.value = null
  if (!c || !can('whatsapp.templates.view')) return
  try {
    const list: Template[] = (await call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: c.number_id } } }))).data ?? []
    const support = templateSupport(list.find((x) => x.name === c.template.name && x.language === c.template.language) ?? {})
    if (support.ok && campaign.value?.id === c.id) message.value = { header: support.header, body: fillBody(support.body, draftFromCampaign(c).values), footer: support.footer, buttons: support.buttons }
  } catch { /* the page works without the preview */ }
}, { immediate: true })

const timeline = computed<Fact[]>(() => {
  const c = campaign.value
  if (!c) return []
  const n = numberById(c.number_id)
  return [
    ...([['created', c.created_at], ['scheduled', c.scheduled_at], ['started', c.started_at], ['completed', c.completed_at], ['cancelled', c.cancelled_at], ['failed', c.failed_at]] as const)
      .filter(([, when]) => !!when).map(([k, when]) => ({ key: k, label: t(`campaigns.detail.at.${k}`), value: at(when) })),
    ...(n ? [{ key: 'number', label: t('campaigns.wizard.number'), value: n.label || n.verified_name || formatPhone(n.display_phone_number ?? '') }] : []),
  ]
})
const audience = computed<Fact[]>(() => {
  const c = campaign.value
  if (!c) return []
  return [
    { key: 'who', label: t('campaigns.audience.who'), value: who.value },
    { key: 'count', label: t('campaigns.audience.fixed'), value: c.audience.count === null ? t('campaigns.detail.audienceLater') : t('campaigns.customers', { n: num(c.audience.count) }, c.audience.count) },
    ...(c.parts?.skipped_recipients ? [{ key: 'skipped', label: t('campaigns.audience.skipped'), value: num(c.parts.skipped_recipients) }] : []),
  ]
})
const partRows = computed<Fact[]>(() => {
  const p = parts.value
  if (!p) return []
  return [
    { key: 'sent', label: t('campaigns.parts.sent'), value: t('campaigns.parts.of', { n: num(p.current), total: num(p.total) }) },
    { key: 'waiting', label: t('campaigns.stat.queuedHint'), value: t('campaigns.customers', { n: num(p.waiting) }, p.waiting) },
    ...(p.nextAt ? [{ key: 'next', label: t('campaigns.parts.next'), value: at(p.nextAt) }] : []),
  ]
})
</script>

<template>
  <UiFrame :aside-label="t('campaigns.detail.message')">
    <template #side><CampaignSide /></template>
    <template #topbar>
      <CampaignCrumb :title="campaign?.name ?? (loading ? '…' : t('nav.campaigns'))" :sub="campaign ? `${who} · ${t(`campaigns.category.${campaign.template.category}`)}` : undefined" />
      <template v-if="campaign">
        <UiChip :tone="campaignChip(campaign.status)">{{ t(`campaigns.status.${campaign.status}`) }}</UiChip>
        <div class="ms-auto flex items-center gap-2">
          <UiButton v-if="campaign.status !== 'draft' && mayReport" variant="secondary" size="sm" :to="`/reports/campaigns/${campaign.id}`"><UiIcon name="results" :size="14" /><span class="max-md:sr-only">{{ t('campaigns.detail.results') }}</span></UiButton>
          <UiButton v-if="campaign.status === 'draft' && can('campaigns.campaigns.create')" :to="{ path: '/campaigns/new', query: { id: campaign.id } }" size="sm">{{ t('campaigns.detail.continue') }}</UiButton>
          <template v-if="tablet && can('campaigns.campaigns.cancel')">
            <UiButton v-if="canCancelRemaining(campaign)" variant="secondary" size="sm" :loading="busy === 'rest'" :disabled="!!busy" @click="cancelRest(campaign)">{{ t('campaigns.parts.cancelAction') }}</UiButton>
            <UiButton v-if="canCancel(campaign.status)" variant="danger-quiet" size="sm" :loading="busy === 'all'" :disabled="!!busy" @click="cancel(campaign)">{{ t('campaigns.cancel.action') }}</UiButton>
          </template>
        </div>
      </template>
    </template>

    <div v-if="loading && !campaign" class="flex flex-col gap-4 px-gutter py-4" aria-busy="true">
      <div class="grid grid-cols-2 gap-3 desk:grid-cols-4"><UiKpi v-for="i in 4" :key="i" label="" loading /></div>
      <UiSkeleton class="h-56 w-full !rounded-card" />
    </div>

    <div v-else-if="error && !campaign" class="px-gutter py-4">
      <UiProblemState v-if="error.status === 404" kind="not-found" :title="t('campaigns.gone.title')" :body="t('campaigns.gone.body')">
        <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
      </UiProblemState>
      <UiErrorState v-else :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :no-retry="error.status === 403" support-to="/support" @retry="load" />
    </div>

    <div v-else-if="campaign" class="flex flex-col gap-4 px-gutter py-4">
      <!-- What the state means, in a sentence -->
      <UiAlert v-if="campaign.status === 'failed'" tone="danger" :title="t('campaigns.detail.failedTitle')">
        {{ t(failureKey(campaign.failure?.code)) }}
        <template v-if="campaign.failure?.code === 'number-disconnected' || campaign.failure?.code?.startsWith('template-')" #action>
          <UiButton to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.detail.openWhatsapp') }}</UiButton>
        </template>
        <template v-else-if="campaign.failure?.code === 'campaign-audience-empty' && can('contacts.consent.manage')" #action>
          <UiButton to="/campaigns/consent" variant="secondary" size="sm">{{ t('consent.import.cta') }}</UiButton>
        </template>
        <template v-else-if="campaign.failure?.code === 'message-budget-reached' && can('message_costs.budget.manage')" #action>
          <UiButton to="/settings/message-costs" variant="secondary" size="sm">{{ t('campaigns.cost.changeBudget') }}</UiButton>
        </template>
      </UiAlert>
      <UiAlert v-else-if="campaign.status === 'scheduled'" :tone="campaign.deferred_for_quiet_hours || campaign.deferred_for_daily_limit ? 'warning' : 'info'" icon="clock" :title="t('campaigns.detail.startsAt', { at: at(campaign.schedule_at) })">
        {{ t(campaign.deferred_for_daily_limit ? 'campaigns.detail.deferredLimit' : campaign.deferred_for_quiet_hours ? 'campaigns.detail.deferred' : 'campaigns.detail.scheduledBody') }}
      </UiAlert>
      <UiAlert v-else-if="parts?.nextAt" tone="info" :title="t('campaigns.parts.waitingTitle', { current: num(parts.current), total: num(parts.total), at: at(parts.nextAt) })">
        {{ t('campaigns.parts.waitingBody', { n: num(parts.waiting) }, parts.waiting) }}
      </UiAlert>
      <UiAlert v-else-if="parts?.cancelled" tone="warning">{{ t('campaigns.parts.cancelledBody') }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'completed' && campaign.failure" tone="warning" :title="t('campaigns.parts.stoppedTitle')">{{ t(failureKey(campaign.failure.code)) }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'draft'" tone="info">{{ t('campaigns.detail.draftBody') }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'cancelled'" tone="warning">{{ t(stats ? 'campaigns.detail.cancelledSending' : 'campaigns.detail.cancelledBefore', { n: num(stats?.cancelled ?? 0) }, stats?.cancelled ?? 0) }}</UiAlert>

      <UiAlert v-if="stalled" tone="warning" :title="t('campaigns.detail.stalledTitle')">
        {{ t('campaigns.detail.stalledBody') }}
        <template #action><UiButton variant="secondary" size="sm" @click="load">{{ t('campaigns.detail.refresh') }}</UiButton></template>
      </UiAlert>

      <template v-if="stats">
        <div class="grid grid-cols-2 gap-3 desk:grid-cols-4">
          <UiKpi :label="t('campaigns.stat.audience')" :value="stats.total" :hint="who" />
          <UiKpi :label="t('campaigns.stat.queued')" :value="stats.queued" :hint="t('campaigns.stat.queuedHint')" />
          <UiKpi :label="t('campaigns.stat.failed')" :value="stats.failed" :tone="stats.failed ? 'danger' : 'default'" :hint="t('campaigns.stat.failedHint')" />
          <UiKpi :label="t('campaigns.stat.cancelled')" :value="stats.cancelled" />
        </div>

        <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="campaign-funnel">
          <header class="flex items-center justify-between gap-3">
            <h2 id="campaign-funnel" class="text-title font-semibold">{{ t('campaigns.funnel.title') }}</h2>
            <UiChip v-if="campaign.status === 'sending'" tone="info">{{ t('campaigns.status.sending') }}</UiChip>
          </header>
          <ol class="mt-3 flex flex-col gap-3">
            <li v-for="s in steps" :key="s.id" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 md:grid-cols-[5.5rem_minmax(0,1fr)_auto]">
              <span class="font-medium">{{ t(`campaigns.funnel.${s.id}`) }}</span>
              <span class="flex min-w-24 items-baseline justify-end gap-2.5 md:order-last"><strong class="font-semibold">{{ num(s.count) }}</strong><span class="min-w-11 text-end text-caption text-muted">{{ formatPercent(s.share, locale) }}</span></span>
              <span class="h-2 overflow-hidden rounded-chip bg-surface-sunken max-md:col-span-2 md:h-4" aria-hidden="true"><span class="block h-full rounded-chip transition-[width] duration-base" :class="BAR[s.id]" :style="{ width: `${Math.round((s.share ?? 0) * 1000) / 10}%` }" /></span>
            </li>
          </ol>
          <footer class="mt-3 flex flex-wrap items-center justify-between gap-2 text-caption text-muted">
            <p>{{ t('campaigns.funnel.sub') }} {{ t(live ? 'campaigns.detail.updating' : 'campaigns.detail.updated') }} <bdi>{{ formatTime(stats.updated_at, locale, timeZone) }}</bdi></p>
            <UiButton variant="secondary" size="sm" @click="load"><UiIcon name="refresh" :size="14" />{{ t('campaigns.detail.refresh') }}</UiButton>
          </footer>
        </section>

        <div v-if="parts || resultRows.length" class="grid gap-4 desk:grid-cols-2">
          <section v-if="parts" class="rounded-card border border-line bg-surface p-4" aria-labelledby="campaign-parts">
            <h2 id="campaign-parts" class="text-title font-semibold">{{ t('campaigns.parts.title') }}</h2>
            <p class="text-caption text-muted">{{ t('campaigns.parts.why') }}</p>
            <CampaignFacts class="mt-1" :rows="partRows" />
          </section>
          <section v-if="resultRows.length" class="rounded-card border border-line bg-surface p-4" aria-labelledby="campaign-results">
            <header class="flex items-center justify-between gap-3">
              <h2 id="campaign-results" class="text-title font-semibold">{{ t(campaign.status === 'sending' ? 'campaigns.results.soFar' : 'campaigns.results.title') }}</h2>
              <NuxtLink :to="`/reports/campaigns/${campaign.id}`" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('campaigns.results.full') }}</NuxtLink>
            </header>
            <CampaignFacts class="mt-1" :rows="resultRows" />
            <p class="mt-1.5 text-caption text-muted">{{ t('campaigns.results.note') }}</p>
          </section>
        </div>

        <CampaignFailures v-if="stats.failed > 0" :campaign="campaign.id" :failed="stats.failed" />
      </template>
      <UiEmptyState v-else-if="campaign.status === 'scheduled'" compact icon="clock" :title="t('campaigns.detail.noStatsTitle')" :body="t('campaigns.detail.noStatsBody')" />

      <!-- on a phone the message and the details are part of the page (W32-M), not a folded panel -->
      <CampaignAbout v-if="!tablet" :campaign="campaign" :message="message" :timeline="timeline" :audience="audience" />
    </div>

    <UiBottomBar v-if="campaign && can('campaigns.campaigns.cancel') && canCancel(campaign.status)" phone-only :label="t('campaigns.menu.label')">
      <UiButton v-if="canCancelRemaining(campaign)" variant="secondary" :loading="busy === 'rest'" :disabled="!!busy" @click="cancelRest(campaign)">{{ t('campaigns.parts.cancelAction') }}</UiButton>
      <UiButton variant="danger-quiet" :loading="busy === 'all'" :disabled="!!busy" @click="cancel(campaign)">{{ t('campaigns.cancel.action') }}</UiButton>
    </UiBottomBar>

    <template v-if="campaign && tablet" #aside>
      <UiEndPanel :closable="false" :title="t('campaigns.detail.message')"><CampaignAbout :campaign="campaign" :message="message" :timeline="timeline" :audience="audience" /></UiEndPanel>
    </template>
  </UiFrame>
</template>
