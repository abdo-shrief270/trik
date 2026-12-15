<script setup lang="ts">
import type { components } from '~/types/api'
import { fillBody, templateSupport } from '../../../inbox/utils/templates'
import { campaignError, campaignTone, canCancel, canCancelRemaining, draftFromCampaign, failureKey, funnel, partsState, sendProgress } from '../../utils/campaigns'

type Template = components['schemas']['Template']

/**
 * A campaign: its state, live counters with the sent → delivered → read funnel, and cancel. The numbers refresh by
 * polling (`useCampaign`); nothing that changes on a poll sits in a live region.
 */
const { t, locale } = useI18n()
const route = useRoute()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const { enabled } = useFeatures()

const id = computed(() => String(route.params.id))
const { campaign, loading, error, stalled, load, set } = useCampaign(id)
useHead({ title: () => `${campaign.value?.name ?? t('nav.campaigns')} · ${t('brand.name')}` })

const num = (n?: number | null) => (n == null ? '—' : formatNumber(n, locale.value))
const stats = computed(() => campaign.value?.stats ?? null)
const steps = computed(() => funnel(stats.value))
const progress = computed(() => sendProgress(stats.value))
const live = computed(() => campaign.value?.status === 'sending' || campaign.value?.status === 'scheduled')

// ---- cancel -------------------------------------------------------------------------------------------------------
const cancelling = ref(false)
async function cancel() {
  const c = campaign.value
  if (!c || cancelling.value) return
  cancelling.value = true // before the confirmation, so a double click cannot queue two
  const ok = await confirm({
    title: t('campaigns.cancel.title'),
    body: t(`campaigns.cancel.body.${c.status === 'sending' ? 'sending' : c.status === 'scheduled' ? 'scheduled' : 'draft'}`, { n: num(c.stats?.queued ?? 0) }),
    confirmLabel: t('campaigns.cancel.action'),
    cancelLabel: t('campaigns.cancel.keep'),
    tone: 'danger',
  })
  if (!ok) return void (cancelling.value = false)
  try {
    set((await call(useApi().POST('/campaigns/{campaign}/cancel', { params: { ...inWorkspace(), path: { campaign: c.id } } }))).data)
    toast.success(t('campaigns.toast.cancelled'))
  } catch (e) {
    const err = e instanceof ApiError ? campaignError(e.problem) : null
    toast.error(err ? t(err.key, err.params ?? {}) : t('errors.generic'))
    // it ended meanwhile (409 campaign-state): show what it is now
    if (err?.effect === 'campaign') void load()
  } finally {
    cancelling.value = false
  }
}

// ---- the remaining parts (a campaign over the daily limit goes out in parts, one a day) ---------------------------
const parts = computed(() => (campaign.value ? partsState(campaign.value) : null))
const cancellingRest = ref(false)
async function cancelRemaining() {
  const c = campaign.value
  if (!c || cancellingRest.value) return
  cancellingRest.value = true
  const ok = await confirm({
    title: t('campaigns.parts.cancelTitle'),
    body: t('campaigns.parts.cancelBody', { n: num(c.parts?.remaining_recipients ?? 0) }),
    confirmLabel: t('campaigns.parts.cancelAction'),
    cancelLabel: t('campaigns.parts.keep'),
    tone: 'danger',
  })
  if (!ok) return void (cancellingRest.value = false)
  try {
    set((await call(useApi().POST('/campaigns/{campaign}/cancel-remaining', { params: { ...inWorkspace(), path: { campaign: c.id } } }))).data)
    toast.success(t('campaigns.parts.toastCancelled'))
  } catch (e) {
    const err = e instanceof ApiError ? campaignError(e.problem) : null
    toast.error(err ? t(err.key, err.params ?? {}) : t('errors.generic'))
    if (err?.effect === 'campaign') void load()
  } finally {
    cancellingRest.value = false
  }
}

// ---- the message that goes out (best effort: needs the number's templates) ----------------------------------------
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

const timeline = computed(() => {
  const c = campaign.value
  if (!c) return []
  return ([
    ['created', c.created_at], ['scheduled', c.scheduled_at], ['started', c.started_at], ['completed', c.completed_at], ['cancelled', c.cancelled_at], ['failed', c.failed_at],
  ] as const).filter((e): e is readonly [typeof e[0], string] => !!e[1])
})
</script>

<template>
  <UiPage width="page">
    <div v-if="loading && !campaign" aria-busy="true">
      <UiSkeleton class="h-10 w-72" />
      <div class="mt-6 grid grid-cols-2 gap-3 md:grid-cols-4"><UiStat v-for="i in 4" :key="i" label="" loading /></div>
      <UiSkeleton class="mt-4 h-56 w-full !rounded-card" />
    </div>

    <template v-else-if="error && !campaign">
      <UiPageHeader :title="t('nav.campaigns')" back-to="/campaigns" :back-label="t('nav.campaigns')" />
      <UiCard v-if="error.status === 404">
        <UiEmptyState icon="megaphone" :title="t('campaigns.gone.title')" :body="t('campaigns.gone.body')">
          <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
        </UiEmptyState>
      </UiCard>
      <UiErrorState v-else :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :no-retry="error.status === 403" support-to="/support" @retry="load" />
    </template>

    <template v-else-if="campaign">
      <UiPageHeader :title="campaign.name" back-to="/campaigns" :back-label="t('nav.campaigns')" :help-href="helpUrl('campaigns', locale)">
        <template #badge>
          <UiBadge :tone="campaignTone(campaign.status)">{{ t(`campaigns.status.${campaign.status}`) }}</UiBadge>
          <UiBadge v-if="parts" tone="neutral" class="ms-1.5">{{ t('campaigns.parts.badge', { current: num(parts.current), total: num(parts.total) }) }}</UiBadge>
        </template>
        <template #actions>
          <!-- what it brought back and what it cost (#144), where reports are on -->
          <UiButton v-if="campaign.status !== 'draft' && enabled('reports') && can('analytics.reports.view')" variant="ghost" size="sm" :to="`/reports/campaigns/${campaign.id}`">{{ t('campaigns.detail.results') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
          <UiButton v-if="campaign.status === 'draft' && can('campaigns.campaigns.create')" :to="{ path: '/campaigns/new', query: { id: campaign.id } }" size="sm">{{ t('campaigns.detail.continue') }}</UiButton>
          <UiButton v-if="canCancelRemaining(campaign) && can('campaigns.campaigns.cancel')" variant="secondary" size="sm" :loading="cancellingRest" @click="cancelRemaining">{{ t('campaigns.parts.cancelAction') }}</UiButton>
          <UiButton v-if="canCancel(campaign.status) && can('campaigns.campaigns.cancel')" variant="danger" size="sm" :loading="cancelling" @click="cancel">{{ t('campaigns.cancel.action') }}</UiButton>
        </template>
      </UiPageHeader>

      <!-- What the state means, in a sentence -->
      <UiAlert v-if="campaign.status === 'failed'" tone="danger" :title="t('campaigns.detail.failedTitle')" class="mb-4">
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
      <UiAlert v-else-if="campaign.status === 'scheduled'" :tone="campaign.deferred_for_quiet_hours || campaign.deferred_for_daily_limit ? 'warning' : 'info'" icon="clock" :title="t('campaigns.detail.startsAt', { at: formatDateTime(campaign.schedule_at, locale) })" class="mb-4">
        {{ t(campaign.deferred_for_daily_limit ? 'campaigns.detail.deferredLimit' : campaign.deferred_for_quiet_hours ? 'campaigns.detail.deferred' : 'campaigns.detail.scheduledBody') }}
      </UiAlert>
      <UiAlert v-else-if="parts?.nextAt" tone="info" icon="calendar" :title="t('campaigns.parts.waitingTitle', { current: num(parts.current), total: num(parts.total), at: formatDateTime(parts.nextAt, locale) })" class="mb-4">
        {{ t('campaigns.parts.waitingBody', { n: num(parts.waiting) }) }}
      </UiAlert>
      <UiAlert v-else-if="parts?.cancelled" tone="warning" class="mb-4">{{ t('campaigns.parts.cancelledBody') }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'completed' && campaign.failure" tone="warning" :title="t('campaigns.parts.stoppedTitle')" class="mb-4">{{ t(failureKey(campaign.failure.code)) }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'draft'" tone="info" class="mb-4">{{ t('campaigns.detail.draftBody') }}</UiAlert>
      <UiAlert v-else-if="campaign.status === 'cancelled'" tone="warning" class="mb-4">{{ t(stats ? 'campaigns.detail.cancelledSending' : 'campaigns.detail.cancelledBefore', { n: num(stats?.cancelled ?? 0) }) }}</UiAlert>

      <UiAlert v-if="stalled" tone="warning" class="mb-4" :title="t('campaigns.detail.stalledTitle')">
        {{ t('campaigns.detail.stalledBody') }}
        <template #action><UiButton variant="secondary" size="sm" @click="load">{{ t('campaigns.detail.refresh') }}</UiButton></template>
      </UiAlert>

      <template v-if="stats">
        <!-- Progress while it goes out -->
        <UiCard v-if="campaign.status === 'sending' && progress !== null" class="mb-4">
          <div class="flex items-baseline justify-between gap-3">
            <p class="font-semibold">{{ t('campaigns.detail.progress') }}</p>
            <p class="text-sm text-muted tabular-nums"><bdi>{{ num(stats.total - stats.queued) }} / {{ num(stats.total) }}</bdi></p>
          </div>
          <div class="mt-2 h-2.5 rounded-chip bg-surface-sunken" role="progressbar" :aria-label="t('campaigns.detail.progress')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="Math.round(progress * 100)">
            <div class="h-2.5 rounded-chip bg-indigo transition-[width] duration-base" :style="{ width: `${Math.round(progress * 100)}%` }" />
          </div>
        </UiCard>

        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
          <UiStat :label="t('campaigns.stat.audience')" :value="stats.total" />
          <UiStat :label="t('campaigns.stat.queued')" :value="stats.queued" :hint="campaign.status === 'sending' ? t('campaigns.stat.queuedHint') : undefined" />
          <UiStat :label="t('campaigns.stat.failed')" :value="stats.failed" :tone="stats.failed ? 'danger' : 'default'" :hint="t('campaigns.stat.failedHint')" />
          <UiStat :label="t('campaigns.stat.cancelled')" :value="stats.cancelled" />
        </div>

        <UiCard class="mt-4" :title="t('campaigns.funnel.title')" :description="t('campaigns.funnel.sub')">
          <ol class="space-y-4">
            <li v-for="s in steps" :key="s.id">
              <div class="flex items-baseline justify-between gap-3">
                <span class="font-semibold">{{ t(`campaigns.funnel.${s.id}`) }}</span>
                <span class="tabular-nums"><bdi><span class="font-display text-title font-bold">{{ num(s.count) }}</span> <span class="text-sm text-muted">{{ formatPercent(s.share, locale, 0) }}</span></bdi></span>
              </div>
              <div class="mt-1.5 h-3 rounded-chip bg-surface-sunken" aria-hidden="true">
                <div class="h-3 rounded-chip transition-[width] duration-base" :class="{ sent: 'bg-indigo/45', delivered: 'bg-indigo/75', read: 'bg-indigo' }[s.id]" :style="{ width: `${Math.round((s.share ?? 0) * 100)}%` }" />
              </div>
            </li>
          </ol>
          <template #footer>
            <p class="flex flex-wrap items-center gap-x-2 text-caption text-muted">
              <UiSpinner v-if="live" class="!size-3.5" aria-hidden="true" />
              <span>{{ t(live ? 'campaigns.detail.updating' : 'campaigns.detail.updated') }} <bdi>{{ formatTime(stats.updated_at, locale) }}</bdi></span>
            </p>
          </template>
        </UiCard>
      </template>
      <UiCard v-else-if="campaign.status === 'scheduled'" class="mt-4">
        <UiEmptyState compact icon="clock" :title="t('campaigns.detail.noStatsTitle')" :body="t('campaigns.detail.noStatsBody')" />
      </UiCard>

      <div class="mt-4 grid gap-4 md:grid-cols-2">
        <UiCard :title="t('campaigns.detail.message')">
          <p class="flex flex-wrap items-center gap-2">
            <span class="min-w-0 truncate font-semibold" dir="ltr">{{ campaign.template.name }}</span>
            <UiBadge tone="neutral"><span dir="ltr">{{ campaign.template.language.replace('_', '-') }}</span></UiBadge>
            <UiBadge :tone="campaign.template.category === 'marketing' ? 'indigo' : 'info'">{{ t(`campaigns.category.${campaign.template.category}`) }}</UiBadge>
          </p>
          <CampaignMessagePreview v-if="message" class="mt-3" v-bind="message" />
          <p class="mt-3 text-caption text-muted">{{ t(`campaigns.wizard.audience.rule.${campaign.audience.purpose}`) }}</p>
        </UiCard>
        <UiCard :title="t('campaigns.detail.timeline')">
          <dl class="space-y-2.5 text-body">
            <div v-for="[k, at] in timeline" :key="k" class="flex items-baseline justify-between gap-4">
              <dt class="text-muted">{{ t(`campaigns.detail.at.${k}`) }}</dt>
              <dd class="text-end tabular-nums"><bdi>{{ formatDateTime(at, locale) }}</bdi></dd>
            </div>
            <div v-if="campaign.status === 'scheduled' || campaign.status === 'draft'" class="flex items-baseline justify-between gap-4">
              <dt class="text-muted">{{ t('campaigns.stat.audience') }}</dt>
              <dd class="text-end">{{ t('campaigns.detail.audienceLater') }}</dd>
            </div>
          </dl>
        </UiCard>
      </div>
    </template>
  </UiPage>
</template>
