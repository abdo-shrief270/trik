<script setup lang="ts">
import { stepAfter, stepBefore } from '../../utils/campaigns'

/**
 * New campaign (W31): the message, who receives it, when, and what it costs, on one page with the preview beside it;
 * on a phone each part is a step and the last one reviews it all. The draft saves itself; nothing is sent before the
 * seller confirms the number of people and the cost (useCampaignDraft).
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can, loaded } = usePermissions()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('campaigns.new')} · ${t('brand.name')}` })

const d = useCampaignDraft()
provide(CAMPAIGN_DRAFT, d)
const { step, campaignId, savedAt, preview, stepError, fatal, booting, busy, dirty, problems, mode, blockers, sending, startsAt } = d

const allowed = computed(() => can('campaigns.campaigns.create'))
const maySend = computed(() => can('campaigns.campaigns.send'))
const action = computed(() => t(mode.value === 'later' ? 'campaigns.review.schedule.action' : 'campaigns.review.sendNow'))
const saveNote = computed(() => (busy.value ? t('campaigns.compose.saving') : savedAt.value && !dirty.value ? t('campaigns.compose.savedAt', { at: formatTime(savedAt.value, locale.value) }) : ''))
const num = (n: number) => formatNumber(n, locale.value)
const next = computed(() => stepAfter(step.value))
const before = computed(() => stepBefore(step.value))
const shows = (s: typeof step.value) => tablet.value || step.value === s
</script>

<template>
  <UiFrame :aside-label="t('campaigns.compose.preview')">
    <template #side><CampaignSide /></template>
    <template #topbar>
      <CampaignCrumb :title="t('campaigns.new')" :sub="saveNote || t('campaigns.status.draft')" />
      <UiChip class="max-md:hidden">{{ t('campaigns.status.draft') }}</UiChip>
      <div v-if="!booting && !fatal && allowed" class="ms-auto flex items-center gap-2.5 max-md:hidden">
        <span class="text-caption text-muted">{{ saveNote }}</span>
        <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('ui.close') }}</UiButton>
        <UiButton v-if="maySend" size="sm" :loading="sending" :disabled="session.suspended || blockers.length > 0" @click="d.send">{{ action }}</UiButton>
      </div>
    </template>

    <div v-if="booting" class="flex flex-col gap-4 px-gutter py-4" aria-busy="true"><UiSkeleton class="h-72 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
    <div v-else-if="fatal" class="px-gutter py-4">
      <UiProblemState v-if="fatal.status === 404" kind="not-found" :title="t(campaignId ? 'campaigns.gone.title' : 'campaigns.unavailable.title')" :body="t(campaignId ? 'campaigns.gone.body' : 'campaigns.unavailable.body')">
        <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
      </UiProblemState>
      <UiErrorState v-else :message="t(problemMessageKey(fatal.problem))" :request-id="fatal.problem.requestId" :no-retry="fatal.status === 403" support-to="/support" @retry="d.boot" />
    </div>
    <div v-else-if="loaded && !allowed" class="px-gutter py-4"><UiProblemState kind="permission" :title="t('campaigns.noPermission.title')" :body="t('campaigns.noPermission.body')" /></div>

    <form v-else class="flex flex-1 flex-col" novalidate @submit.prevent>
      <div class="flex flex-col gap-3 px-gutter py-4">
        <CampaignSteps v-if="!tablet" :current="step" :can-open="d.canOpen" @open="d.go" />
        <CampaignStepMessage v-if="shows('template')" />
        <CampaignStepAudience v-if="shows('audience')" />
        <CampaignStepWhen v-if="shows('when')" />
        <CampaignReview v-if="!tablet && step === 'review'" />

        <!-- what it will cost, and what that does to the month's budget (#125) -->
        <CampaignCostEstimate v-if="shows('review') && preview?.cost_estimate" :estimate="preview.cost_estimate" :blocked="blockers.includes('message-budget-reached')" :stale="busy || dirty" />

        <template v-if="shows('review') && preview">
          <UiAlert v-for="b in blockers.filter((x) => x !== 'message-budget-reached')" :key="b" tone="danger" :title="t(`campaigns.review.blocker.${b}.title`)">
            {{ t(`campaigns.review.blocker.${b}.body`, { n: num(preview.audience_count), left: num(preview.daily_cap.remaining), cap: num(preview.daily_cap.cap) }) }}
            <template v-if="b === 'campaign-audience-empty' && preview.purpose === 'marketing' && can('contacts.consent.manage')" #action>
              <UiButton to="/campaigns/consent" variant="secondary" size="sm">{{ t('consent.import.cta') }}</UiButton>
            </template>
          </UiAlert>
        </template>
        <UiAlert v-if="stepError" tone="danger" live="assertive">
          {{ stepError.text }}
          <template v-if="stepError.whatsapp || stepError.billing || stepError.budget || stepError.retry" #action>
            <UiButton v-if="stepError.whatsapp" to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.wizard.noNumber.action') }}</UiButton>
            <UiButton v-else-if="stepError.billing" to="/settings/billing" variant="secondary" size="sm">{{ t('campaigns.errors.billing-action') }}</UiButton>
            <UiButton v-else-if="stepError.budget && can('message_costs.budget.manage')" to="/settings/message-costs" variant="secondary" size="sm">{{ t('campaigns.cost.changeBudget') }}</UiButton>
            <UiButton v-else-if="stepError.retry" variant="secondary" size="sm" @click="stepError.retry === 'send' ? d.send() : d.save()">{{ t('ui.error.retry') }}</UiButton>
          </template>
        </UiAlert>

        <div v-if="tablet" class="flex flex-wrap items-center justify-between gap-3">
          <UiButton to="/campaigns" variant="ghost" size="sm"><UiIcon name="chevronRight" :size="14" class="rotate-180" />{{ t('campaigns.backToList') }}</UiButton>
          <div class="flex flex-wrap items-center gap-3">
            <span class="text-caption text-muted">{{ maySend ? (startsAt && mode === 'later' ? t('campaigns.review.confirm.laterBody', { at: startsAt }) : t('campaigns.compose.asks')) : t('campaigns.review.noSend') }}</span>
            <UiButton v-if="maySend" :loading="sending" :disabled="session.suspended || blockers.length > 0" data-campaign-send @click="d.send">{{ action }}</UiButton>
          </div>
        </div>
        <p v-else-if="step === 'template' && problems.length && d.attempted.value" class="text-caption text-danger" role="alert">{{ t(`campaigns.wizard.problem.${problems[0]}`) }}</p>
      </div>

      <UiBottomBar v-if="!tablet" :label="t('campaigns.wizard.steps')">
        <template v-if="step === 'review'" #note>{{ maySend ? (mode === 'later' && startsAt ? t('campaigns.review.confirm.laterBody', { at: startsAt }) : t('campaigns.compose.asks')) : t('campaigns.review.noSend') }}</template>
        <UiButton v-if="before" variant="secondary" @click="d.go(before)">{{ t('campaigns.wizard.back') }}</UiButton>
        <UiButton v-if="next" :loading="busy" data-wizard-next @click="d.forward(next)">{{ t('campaigns.compose.nextTo', { step: t(`campaigns.compose.short.${next}`) }) }}</UiButton>
        <UiButton v-else-if="maySend" :loading="sending" :disabled="session.suspended || blockers.length > 0" data-campaign-send @click="d.send">{{ action }}</UiButton>
      </UiBottomBar>
    </form>

    <template v-if="tablet && !booting && !fatal && allowed" #aside><UiEndPanel :closable="false" :title="t('campaigns.compose.preview')"><CampaignChecklist /></UiEndPanel></template>
  </UiFrame>
</template>
