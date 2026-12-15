<script setup lang="ts">
import type { components } from '~/types/api'
import { fillBody, idempotencyKeeper, type TemplateSupport } from '../../../inbox/utils/templates'
import {
  campaignError, campaignTemplates, canOpenStep, draftFromCampaign, draftPayload, draftProblems, emptyDraft, estimate, saveAction, scheduleInstant,
  capSourceKey, sendBlockers, splitSummary, stepAfter, stepBefore,
  type CampaignCategory, type CampaignPreview, type DraftPayload, type SendMode, type WizardStep,
} from '../../utils/campaigns'

type Template = components['schemas']['Template']
type WaNumber = components['schemas']['WhatsAppNumber']
type Choice = { template: Template; category: CampaignCategory; support: TemplateSupport }

/**
 * New campaign: template → audience → review, then send now or schedule. The draft is saved when the first step is
 * left (its id goes in the URL, so a reload or the back button resumes it); nothing is sent before the last button.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can } = usePermissions()
useHead({ title: () => `${t('campaigns.new')} · ${t('brand.name')}` })

const step = ref<WizardStep>('template')
const draft = reactive(emptyDraft())
const campaignId = computed(() => (typeof route.query.id === 'string' && route.query.id ? route.query.id : null))
const saved = ref<DraftPayload | null>(null)
const preview = ref<CampaignPreview | null>(null)
const category = ref<CampaignCategory | null>(null)
const heading = ref<HTMLElement | null>(null)

// ---- step 1: number, template, values ---------------------------------------------------------------------------
const numbers = ref<WaNumber[]>([])
const numbersState = ref<'loading' | 'ready' | 'error'>('loading')
const templates = ref<Template[]>([])
const templatesState = ref<'idle' | 'loading' | 'ready' | 'error' | 'forbidden'>('idle')
const loadError = ref<ApiError | null>(null)
/** The page cannot be used at all: Campaigns is off for the workspace (404), or the draft is gone. */
const fatal = ref<ApiError | null>(null)
const booting = ref(true)

const numberOptions = computed(() => numbers.value.map((n) => ({ value: n.id ?? '', label: `${n.verified_name ?? ''} ${formatPhone(n.display_phone_number ?? '')}`.trim() })))
const choices = computed<Choice[]>(() => campaignTemplates(templates.value))
const usable = computed(() => choices.value.filter((c) => c.support.ok))
const unusable = computed(() => choices.value.filter((c) => !c.support.ok))
const chosen = computed(() => choices.value.find((c) => c.template.name === draft.template?.name && c.template.language === draft.template?.language) ?? null)
const chosenSupport = computed(() => (chosen.value?.support.ok ? chosen.value.support : null))

async function loadNumbers() {
  numbersState.value = 'loading'
  try {
    const all = (await call(useApi().GET('/whatsapp/numbers', { params: inWorkspace() }))).data ?? []
    numbers.value = all.filter((n) => n.status === 'active' && n.id)
    if (!draft.numberId && numbers.value.length === 1) draft.numberId = numbers.value[0]!.id ?? ''
    numbersState.value = 'ready'
  } catch (e) {
    loadError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    numbersState.value = 'error'
  }
}
async function loadTemplates() {
  const number = draft.numberId
  if (!number) return void (templatesState.value = 'idle')
  templatesState.value = 'loading'
  try {
    const res = await withRetry(() => call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number } } })))
    if (draft.numberId !== number) return
    templates.value = res.data ?? []
    templatesState.value = 'ready'
    // a resumed draft knows its values but not how many the template takes: the template says
    if (chosenSupport.value) draft.count = chosenSupport.value.count
    // its template is no longer one a campaign can send (paused, removed, a kind this screen can't fill): choose again
    else if (draft.template) draft.template = null
  } catch (e) {
    if (draft.numberId !== number) return
    templatesState.value = e instanceof ApiError && e.status === 403 ? 'forbidden' : 'error'
    loadError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  }
}
watch(() => draft.numberId, (now, before) => {
  if (before && now !== before) draft.template = null
  void loadTemplates()
})

function choose(c: Choice) {
  if (!c.support.ok) return
  const same = draft.template?.name === c.template.name && draft.template?.language === c.template.language
  draft.template = { name: c.template.name ?? '', language: c.template.language ?? '' }
  draft.count = c.support.count
  if (!same) draft.values = Array.from({ length: c.support.count }, () => '')
  stepError.value = null
}
const bodyPreview = computed(() => (chosenSupport.value ? fillBody(chosenSupport.value.body, draft.values) : ''))
const langLabel = (l?: string) => (l ?? '').replace('_', '-')
const reason = (s: TemplateSupport) => (s.ok ? '' : t(`inbox.templates.unsupported.${s.reason}`))

// ---- moving between steps ---------------------------------------------------------------------------------------
const attempted = ref(false)
const busy = ref(false)
const stepError = ref<{ text: string; whatsapp?: boolean; billing?: boolean; budget?: boolean } | null>(null)
const problems = computed(() => draftProblems(draft))
const fieldError = (p: 'name' | 'number' | 'template' | 'values') => {
  if (!attempted.value) return undefined
  if (p === 'name' && problems.value.includes('name-long')) return t('campaigns.wizard.problem.name-long')
  return problems.value.includes(p) ? t(`campaigns.wizard.problem.${p}`) : undefined
}
const dirty = computed(() => !!saved.value && !problems.value.length && JSON.stringify(draftPayload(draft)) !== JSON.stringify(saved.value))
const canOpen = (s: WizardStep) => canOpenStep(s, { saved: !!campaignId.value && !!saved.value, preview: !!preview.value, dirty: dirty.value || problems.value.length > 0 })

async function go(to: WizardStep) {
  step.value = to
  stepError.value = null
  await nextTick()
  heading.value?.focus()
}

/** Shows a refusal in the seller's words and does what it asks for (stale templates, a moved audience, a new state). */
async function explain(e: unknown) {
  if (!(e instanceof ApiError)) return void (stepError.value = { text: t('errors.generic') })
  const err = campaignError(e.problem)
  stepError.value = { text: t(err.key, err.params ?? {}), whatsapp: e.code === 'number-disconnected', billing: err.effect === 'billing', budget: err.effect === 'budget' }
  if (err.effect === 'templates') {
    draft.template = null
    await go('template')
    stepError.value = { text: t(err.key, err.params ?? {}) }
    void loadTemplates()
  } else if (err.effect === 'preview' || err.effect === 'budget') {
    // the audience, the limit or the month's spend moved: the review step shows where things stand now
    await loadPreview().catch(() => {})
  } else if (e.code === 'campaign-state' && campaignId.value) {
    // sent or cancelled from another tab: this is no longer a draft
    toast.info(t(err.key))
    await navigateTo(`/campaigns/${campaignId.value}`, { replace: true })
  }
}

async function loadPreview() {
  if (!campaignId.value) return
  preview.value = (await call(useApi().POST('/campaigns/{campaign}/preview', { params: { ...inWorkspace(), path: { campaign: campaignId.value } } }))).data
}

async function saveAndNext() {
  attempted.value = true
  stepError.value = null
  if (problems.value.length || busy.value) return
  const body = draftPayload(draft)
  busy.value = true
  try {
    const action = saveAction(campaignId.value, saved.value, body)
    if (action === 'create') {
      const created = (await call(useApi().POST('/campaigns', { params: inWorkspace(), body }))).data
      category.value = created.template.category
      await router.replace({ query: { ...route.query, id: created.id } })
    } else if (action === 'update') {
      const updated = (await call(useApi().PATCH('/campaigns/{campaign}', { params: { ...inWorkspace(), path: { campaign: campaignId.value! } }, body }))).data
      category.value = updated.template.category
    }
    saved.value = body
    await loadPreview()
    await go('audience')
  } catch (e) {
    await explain(e)
  } finally {
    busy.value = false
  }
}
async function refreshPreview() {
  busy.value = true
  stepError.value = null
  try {
    await loadPreview()
  } catch (e) {
    await explain(e)
  } finally {
    busy.value = false
  }
}
const back = () => {
  const to = stepBefore(step.value)
  if (to) void go(to)
}
const forward = () => {
  const to = stepAfter(step.value)
  if (to && canOpen(to)) void go(to)
}

// ---- step 3: now or later, and the send -------------------------------------------------------------------------
const mode = ref<SendMode>('now')
const date = ref('')
const time = ref('')
const sendAttempted = ref(false)
const sending = ref(false)
const keys = idempotencyKeeper()
const pad = (n: number) => String(n).padStart(2, '0')
const ymd = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const minDate = computed(() => ymd(new Date()))
const maxDate = computed(() => ymd(new Date(Date.now() + 30 * 86_400_000)))
const schedule = computed(() => scheduleInstant(date.value, time.value, Date.now()))
const scheduleError = computed(() => (mode.value === 'later' && sendAttempted.value && !schedule.value.ok ? t(`campaigns.review.schedule.${schedule.value.reason}`) : undefined))
const blockers = computed(() => (preview.value ? sendBlockers(preview.value, mode.value) : []))
const num = (n: number) => formatNumber(n, locale.value)
// "send now" over what is left today: part 1 now, the rest on the next days (null when it all goes today)
const split = computed(() => (preview.value && mode.value === 'now' ? splitSummary(preview.value) : null))
const capSource = computed(() => (preview.value ? t(capSourceKey(preview.value.daily_cap.source), { plan: preview.value.daily_cap.plan ?? '' }) : ''))
const eta = computed(() => {
  const e = estimate(preview.value?.estimated_seconds ?? 0)
  return t(`campaigns.estimate.${e.unit}`, { n: num(e.n) })
})

async function send() {
  sendAttempted.value = true
  stepError.value = null
  const p = preview.value
  const id = campaignId.value
  if (!p || !id || sending.value || blockers.value.length) return
  const at = mode.value === 'later' ? schedule.value : null
  if (at && !at.ok) return
  const when = at?.ok ? formatDateTime(at.iso, locale.value) : ''
  // taken before the confirmation: a double click (or Enter twice) must not queue two dialogs, i.e. two sends
  sending.value = true
  const ok = await confirm({
    title: t(mode.value === 'later' ? 'campaigns.review.confirm.laterTitle' : 'campaigns.review.confirm.nowTitle', { n: num(p.audience_count) }),
    body: mode.value === 'later'
      ? t('campaigns.review.confirm.laterBody', { at: when })
      : p.deferred_for_quiet_hours ? t('campaigns.review.confirm.deferredBody', { at: formatDateTime(p.starts_at, locale.value, p.quiet_hours.timezone) }) : t('campaigns.review.confirm.nowBody'),
    confirmLabel: t(mode.value === 'later' ? 'campaigns.review.schedule.action' : 'campaigns.review.sendNow'),
  })
  if (!ok) return void (sending.value = false)
  const body = at?.ok ? { schedule_at: at.iso } : {}
  try {
    // one key per attempt: pressing "Try again" after a timeout can never start the campaign twice
    const key = keys.keyFor({ id, ...body })
    const sent = (await call(useApi().POST('/campaigns/{campaign}/send', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { campaign: id } }, body }))).data
    keys.reset()
    toast.success(t(sent.deferred_for_quiet_hours ? 'campaigns.toast.deferred' : mode.value === 'later' ? 'campaigns.toast.scheduled' : 'campaigns.toast.sending'))
    await navigateTo(`/campaigns/${id}`, { replace: true })
  } catch (e) {
    await explain(e)
  } finally {
    sending.value = false
  }
}

// ---- start: the numbers, and the draft being resumed ------------------------------------------------------------
async function boot() {
  booting.value = true
  fatal.value = null
  try {
    if (campaignId.value) {
      const c = (await call(useApi().GET('/campaigns/{campaign}', { params: { ...inWorkspace(), path: { campaign: campaignId.value } } }))).data
      if (c.status !== 'draft') return void (await navigateTo(`/campaigns/${c.id}`, { replace: true }))
      Object.assign(draft, draftFromCampaign(c))
      saved.value = draftPayload(draft)
      category.value = c.template.category
    } else {
      // the flag is checked by the cheapest read, so a workspace without Campaigns is told before filling the form
      await call(useApi().GET('/campaigns', { params: { ...inWorkspace(), query: { per_page: 1 } } }))
    }
    // choosing the number (here, or the only one there is) loads its templates: see the watcher above
    await loadNumbers()
  } catch (e) {
    fatal.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    booting.value = false
  }
}
watch(() => session.workspaceId, (now, before) => {
  if (before && now !== before) return void navigateTo('/campaigns')
  void boot()
}, { immediate: true })
</script>

<template>
  <UiPage width="page">
    <UiPageHeader :title="t('campaigns.new')" back-to="/campaigns" :back-label="t('nav.campaigns')" :help-href="helpUrl('campaigns', locale)" />

    <div v-if="booting" class="space-y-4" aria-busy="true">
      <UiSkeleton class="h-11 w-full" /><UiSkeleton class="h-72 w-full !rounded-card" />
    </div>
    <UiCard v-else-if="fatal?.status === 404">
      <UiEmptyState icon="megaphone" :title="t(campaignId ? 'campaigns.gone.title' : 'campaigns.unavailable.title')" :body="t(campaignId ? 'campaigns.gone.body' : 'campaigns.unavailable.body')">
        <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <UiErrorState v-else-if="fatal" :message="t(problemMessageKey(fatal.problem))" :request-id="fatal.problem.requestId" :no-retry="fatal.status === 403" support-to="/support" @retry="boot" />
    <UiCard v-else-if="!can('campaigns.campaigns.create')">
      <UiEmptyState icon="megaphone" :title="t('campaigns.noPermission.title')" :body="t('campaigns.noPermission.body')" />
    </UiCard>

    <template v-else>
      <CampaignSteps :current="step" :can-open="canOpen" class="mb-5" @open="go" />

      <!-- 1. Template -->
      <form v-if="step === 'template'" class="space-y-4" novalidate @submit.prevent="saveAndNext">
        <h2 ref="heading" tabindex="-1" class="text-h2 font-display font-bold outline-none">{{ t('campaigns.wizard.template.title') }}</h2>
        <UiCard>
          <div class="grid gap-4 md:grid-cols-2">
            <UiInput v-model="draft.name" :label="t('campaigns.wizard.name')" :hint="t('campaigns.wizard.nameHint')" :error="fieldError('name')" :maxlength="120" dir="auto" required />
            <UiSelect
              v-if="numbers.length !== 1"
              v-model="draft.numberId"
              :label="t('campaigns.wizard.number')"
              :options="numberOptions"
              :placeholder="t('campaigns.wizard.numberPick')"
              :error="fieldError('number')"
              :disabled="numbersState !== 'ready' || !numbers.length"
              required
            />
            <div v-else>
              <p class="text-sm font-semibold">{{ t('campaigns.wizard.number') }}</p>
              <p class="mt-2 text-body"><bdi>{{ numbers[0]?.verified_name }}</bdi> <span class="text-muted" dir="ltr">{{ formatPhone(numbers[0]?.display_phone_number ?? '') }}</span></p>
            </div>
          </div>
          <UiAlert v-if="numbersState === 'ready' && !numbers.length" tone="warning" class="mt-4" :title="t('campaigns.wizard.noNumber.title')">
            {{ t('campaigns.wizard.noNumber.body') }}
            <template #action><UiButton to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.wizard.noNumber.action') }}</UiButton></template>
          </UiAlert>
          <UiErrorState v-if="numbersState === 'error'" compact class="mt-4" :message="t(problemMessageKey(loadError!.problem))" @retry="loadNumbers" />
        </UiCard>

        <UiCard v-if="draft.numberId" :title="t('campaigns.wizard.template.pick')" :description="t('campaigns.wizard.template.pickSub')">
          <template #actions>
            <UiButton v-if="templatesState === 'ready'" variant="ghost" size="sm" @click="loadTemplates"><UiIcon name="refresh" :size="16" />{{ t('campaigns.wizard.template.refresh') }}</UiButton>
          </template>
          <div v-if="templatesState === 'loading' || templatesState === 'idle'" class="space-y-2" aria-busy="true"><UiSkeleton v-for="i in 3" :key="i" class="h-16 w-full" /></div>
          <UiAlert v-else-if="templatesState === 'forbidden'" tone="warning">{{ t('campaigns.wizard.template.forbidden') }}</UiAlert>
          <UiErrorState v-else-if="templatesState === 'error'" compact :message="t(campaignError(loadError!.problem).key, campaignError(loadError!.problem).params ?? {})" @retry="loadTemplates" />
          <UiEmptyState v-else-if="!choices.length" compact icon="inbox" :title="t('campaigns.wizard.template.none')" :body="t('campaigns.wizard.template.noneBody')" :learn-more-href="helpUrl('message-templates', locale)">
            <UiButton to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.empty.templates') }}</UiButton>
          </UiEmptyState>
          <template v-else>
            <p v-if="fieldError('template')" class="mb-3 text-caption font-medium text-danger" role="alert">{{ fieldError('template') }}</p>
            <ul class="grid gap-2 md:grid-cols-2" :aria-label="t('campaigns.wizard.template.pick')">
              <li v-for="c in usable" :key="`${c.template.name}:${c.template.language}`">
                <button
                  type="button"
                  class="h-full w-full rounded-control border bg-surface px-4 py-3 text-start"
                  :class="chosen === c ? 'border-indigo shadow-focus' : 'border-line-strong hover:border-indigo'"
                  :aria-pressed="chosen === c"
                  @click="choose(c)"
                >
                  <span class="flex flex-wrap items-center gap-2">
                    <span class="min-w-0 truncate font-semibold" dir="ltr">{{ c.template.name }}</span>
                    <UiBadge tone="neutral"><span dir="ltr">{{ langLabel(c.template.language) }}</span></UiBadge>
                    <UiBadge :tone="c.category === 'marketing' ? 'indigo' : 'info'">{{ t(`campaigns.category.${c.category}`) }}</UiBadge>
                  </span>
                  <span class="mt-1 line-clamp-2 text-sm text-muted" dir="auto">{{ c.support.ok ? c.support.body : '' }}</span>
                </button>
              </li>
              <li v-for="c in unusable" :key="`u:${c.template.name}:${c.template.language}`" class="rounded-control border border-line bg-surface-sunken px-4 py-3">
                <span class="flex flex-wrap items-center gap-2">
                  <span class="min-w-0 truncate font-semibold text-muted" dir="ltr">{{ c.template.name }}</span>
                  <UiBadge tone="neutral"><span dir="ltr">{{ langLabel(c.template.language) }}</span></UiBadge>
                  <UiBadge tone="warning">{{ t('inbox.templates.notSupported') }}</UiBadge>
                </span>
                <span class="mt-1 block text-sm text-muted">{{ reason(c.support) }}</span>
              </li>
            </ul>
          </template>
        </UiCard>

        <UiCard v-if="chosenSupport" :title="t('campaigns.wizard.message.title')" :description="chosenSupport.count ? t('campaigns.wizard.message.sub') : undefined">
          <div class="grid gap-4 md:grid-cols-2">
            <div v-if="chosenSupport.count" class="space-y-3">
              <UiInput
                v-for="i in chosenSupport.count"
                :key="i"
                v-model="draft.values[i - 1]"
                :label="t('inbox.templates.value', { v: `{{${i}}}` })"
                :error="attempted && !(draft.values[i - 1] ?? '').trim() ? t('campaigns.wizard.problem.values') : undefined"
                dir="auto"
                required
              />
            </div>
            <div>
              <p class="mb-1.5 text-sm font-semibold">{{ t('campaigns.wizard.message.preview') }}</p>
              <CampaignMessagePreview :header="chosenSupport.header" :body="bodyPreview" :footer="chosenSupport.footer" :buttons="chosenSupport.buttons" />
            </div>
          </div>
        </UiCard>

        <UiAlert v-if="stepError" tone="danger" live="assertive">{{ stepError.text }}</UiAlert>
        <div class="flex items-center justify-end gap-3">
          <UiButton to="/campaigns" variant="ghost">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" :loading="busy">{{ t('campaigns.wizard.next') }}</UiButton>
        </div>
      </form>

      <!-- 2. Audience -->
      <section v-else-if="step === 'audience' && preview" class="space-y-4">
        <h2 ref="heading" tabindex="-1" class="text-h2 font-display font-bold outline-none">{{ t('campaigns.wizard.audience.title') }}</h2>
        <UiCard>
          <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
              <p class="text-sm font-semibold text-muted">{{ t('campaigns.wizard.audience.count') }}</p>
              <p class="mt-1 font-display text-display font-bold tabular-nums">{{ num(preview.audience_count) }}</p>
              <p class="text-body text-muted">{{ t(`campaigns.wizard.audience.who.${preview.purpose}`) }}</p>
            </div>
            <UiButton variant="secondary" size="sm" :loading="busy" @click="refreshPreview"><UiIcon name="refresh" :size="16" />{{ t('campaigns.wizard.audience.recount') }}</UiButton>
          </div>
          <UiAlert v-if="preview.audience_count === 0" tone="warning" class="mt-4" :title="t('campaigns.wizard.audience.emptyTitle')">
            {{ t(`campaigns.wizard.audience.empty.${preview.purpose}`) }}
            <template v-if="preview.purpose === 'marketing' && can('contacts.consent.manage')" #action>
              <UiButton to="/campaigns/consent" variant="secondary" size="sm"><UiIcon name="upload" :size="16" />{{ t('consent.import.cta') }}</UiButton>
            </template>
          </UiAlert>
        </UiCard>

        <UiCard :title="t('campaigns.wizard.audience.rulesTitle')">
          <template #help><UiHelp :title="t('campaigns.wizard.audience.rulesTitle')" :href="helpUrl('campaign-consent', locale)">{{ t('campaigns.wizard.audience.rulesHelp') }}</UiHelp></template>
          <ul class="space-y-3 text-body">
            <li v-for="p in (['marketing', 'utility'] as const)" :key="p" class="flex items-start gap-3 rounded-control px-3 py-2.5" :class="p === preview.purpose ? 'bg-indigo-soft' : ''">
              <UiBadge :tone="p === 'marketing' ? 'indigo' : 'info'" class="mt-0.5 shrink-0">{{ t(`campaigns.category.${p}`) }}</UiBadge>
              <span>
                {{ t(`campaigns.wizard.audience.rule.${p}`) }}
                <span v-if="p === preview.purpose" class="block text-caption font-semibold text-indigo-strong">{{ t('campaigns.wizard.audience.thisOne') }}</span>
              </span>
            </li>
            <li class="flex items-start gap-3 px-3 text-muted"><UiIcon name="info" :size="18" class="mt-0.5 shrink-0" />{{ t('campaigns.wizard.audience.stop') }}</li>
            <li class="flex items-start gap-3 px-3 text-muted"><UiIcon name="clock" :size="18" class="mt-0.5 shrink-0" />{{ t('campaigns.wizard.audience.frozen') }}</li>
          </ul>
          <template v-if="can('contacts.consent.manage')" #footer>
            <NuxtLink to="/campaigns/consent" class="text-sm font-semibold text-indigo hover:underline">{{ t('campaigns.wizard.audience.addConsent') }}</NuxtLink>
          </template>
        </UiCard>

        <UiAlert v-if="stepError" tone="danger" live="assertive">{{ stepError.text }}</UiAlert>
        <div class="flex items-center justify-between gap-3">
          <UiButton variant="ghost" @click="back"><UiIcon name="arrowStart" :size="16" />{{ t('campaigns.wizard.back') }}</UiButton>
          <UiButton data-wizard-next @click="forward">{{ t('campaigns.wizard.next') }}</UiButton>
        </div>
      </section>

      <!-- 3. Review, then send now or schedule -->
      <form v-else-if="step === 'review' && preview" class="space-y-4" novalidate @submit.prevent="send">
        <h2 ref="heading" tabindex="-1" class="text-h2 font-display font-bold outline-none">{{ t('campaigns.wizard.review.title') }}</h2>
        <UiCard>
          <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-2">
            <div><dt class="text-caption text-muted">{{ t('campaigns.wizard.name') }}</dt><dd class="font-semibold"><bdi>{{ draft.name }}</bdi></dd></div>
            <div>
              <dt class="text-caption text-muted">{{ t('campaigns.col.template') }}</dt>
              <dd class="flex flex-wrap items-center gap-2"><span class="min-w-0 truncate font-semibold" dir="ltr">{{ draft.template?.name }}</span><UiBadge v-if="category" :tone="category === 'marketing' ? 'indigo' : 'info'">{{ t(`campaigns.category.${category}`) }}</UiBadge></dd>
            </div>
            <div><dt class="text-caption text-muted">{{ t('campaigns.wizard.audience.count') }}</dt><dd class="font-semibold tabular-nums">{{ t('campaigns.customers', { n: num(preview.audience_count) }) }}</dd></div>
            <div><dt class="text-caption text-muted">{{ t('campaigns.review.takes') }}</dt><dd class="font-semibold">{{ eta }}</dd></div>
            <div class="sm:col-span-2">
              <dt class="text-caption text-muted">{{ t('campaigns.review.cap') }}</dt>
              <dd>
                <span class="font-semibold tabular-nums">{{ t('campaigns.review.capLeft', { left: num(preview.daily_cap.remaining), cap: num(preview.daily_cap.cap) }) }}</span>
                <span class="ms-2 inline-flex items-center gap-1 text-caption font-semibold" :class="preview.daily_cap.fits ? 'text-success' : 'text-warning'">
                  <UiIcon :name="preview.daily_cap.fits ? 'check' : 'clock'" :size="14" />{{ t(preview.daily_cap.fits ? 'campaigns.review.capFits' : 'campaigns.review.capOver') }}
                </span>
                <span class="mt-0.5 block text-caption text-muted">{{ capSource }} · {{ t('campaigns.review.capResets', { at: formatDateTime(preview.daily_cap.resets_at, locale, preview.daily_cap.timezone) }) }}</span>
              </dd>
            </div>
          </dl>
          <div v-if="chosenSupport" class="mt-5 max-w-md">
            <p class="mb-1.5 text-caption text-muted">{{ t('campaigns.wizard.message.preview') }}</p>
            <CampaignMessagePreview :header="chosenSupport.header" :body="bodyPreview" :footer="chosenSupport.footer" :buttons="chosenSupport.buttons" />
          </div>
        </UiCard>

        <UiCard :title="t('campaigns.review.when')">
          <UiSegmented v-model="mode" :label="t('campaigns.review.when')" :options="[{ value: 'now', label: t('campaigns.review.now') }, { value: 'later', label: t('campaigns.review.later') }]" />
          <div v-if="mode === 'later'" class="mt-4 grid max-w-md grid-cols-2 gap-3">
            <UiDateField v-model="date" :label="t('campaigns.review.schedule.date')" :min="minDate" :max="maxDate" required />
            <UiField v-slot="{ id, describedBy }" :label="t('campaigns.review.schedule.time')">
              <input :id="id" v-model="time" type="time" required :aria-describedby="describedBy" class="h-11 w-full rounded-control border border-line-strong bg-surface px-3 text-body focus:border-indigo focus:shadow-focus focus:outline-none" dir="ltr">
            </UiField>
            <p v-if="scheduleError" class="col-span-2 text-caption font-medium text-danger" role="alert">{{ scheduleError }}</p>
            <p v-else class="col-span-2 text-caption text-muted">{{ t('campaigns.review.schedule.hint') }}</p>
          </div>

          <UiAlert v-if="mode === 'now' && preview.deferred_for_quiet_hours" tone="warning" class="mt-4" icon="clock" :title="t('campaigns.review.quiet.deferredTitle', { at: formatDateTime(preview.starts_at, locale, preview.quiet_hours.timezone) })">
            {{ t('campaigns.review.quiet.body', { start: preview.quiet_hours.start, end: preview.quiet_hours.end, tz: preview.quiet_hours.timezone }) }}
          </UiAlert>
          <p v-else-if="preview.quiet_hours.applies" class="mt-4 flex items-start gap-2 text-caption text-muted">
            <UiIcon name="clock" :size="16" class="mt-0.5 shrink-0" />{{ t('campaigns.review.quiet.body', { start: preview.quiet_hours.start, end: preview.quiet_hours.end, tz: preview.quiet_hours.timezone }) }}
          </p>
        </UiCard>

        <!-- what it will cost, and what that does to the month's budget (#125) -->
        <CampaignCostEstimate v-if="preview.cost_estimate" :estimate="preview.cost_estimate" :blocked="blockers.includes('message-budget-reached')" />

        <UiAlert v-if="split" tone="info" icon="calendar" :title="t('campaigns.review.split.title', { parts: num(split.parts) })">
          {{ t('campaigns.review.split.body', { first: num(split.first), perDay: num(split.perDay), at: formatDateTime(split.lastAt, locale, preview.daily_cap.timezone) }) }}
        </UiAlert>
        <UiAlert v-for="b in blockers.filter((x) => x !== 'message-budget-reached')" :key="b" tone="danger" :title="t(`campaigns.review.blocker.${b}.title`)">
          {{ t(`campaigns.review.blocker.${b}.body`, { n: num(preview.audience_count), left: num(preview.daily_cap.remaining), cap: num(preview.daily_cap.cap) }) }}
          <template v-if="b === 'campaign-audience-empty' && preview.purpose === 'marketing' && can('contacts.consent.manage')" #action>
            <UiButton to="/campaigns/consent" variant="secondary" size="sm">{{ t('consent.import.cta') }}</UiButton>
          </template>
        </UiAlert>
        <UiAlert v-if="stepError" tone="danger" live="assertive">
          {{ stepError.text }}
          <template v-if="stepError.whatsapp" #action><UiButton to="/settings/whatsapp" variant="secondary" size="sm">{{ t('campaigns.wizard.noNumber.action') }}</UiButton></template>
          <template v-else-if="stepError.billing" #action><UiButton to="/settings/billing" variant="secondary" size="sm">{{ t('campaigns.errors.billing-action') }}</UiButton></template>
          <template v-else-if="stepError.budget && can('message_costs.budget.manage')" #action><UiButton to="/settings/message-costs" variant="secondary" size="sm">{{ t('campaigns.cost.changeBudget') }}</UiButton></template>
        </UiAlert>

        <div class="flex flex-wrap items-center justify-between gap-3">
          <UiButton variant="ghost" @click="back"><UiIcon name="arrowStart" :size="16" />{{ t('campaigns.wizard.back') }}</UiButton>
          <div class="flex flex-wrap items-center gap-3">
            <span class="text-caption text-muted">{{ t('campaigns.review.savedDraft') }}</span>
            <UiButton v-if="can('campaigns.campaigns.send')" type="submit" :loading="sending" :disabled="blockers.length > 0">
              {{ mode === 'later' ? t('campaigns.review.schedule.action') : t('campaigns.review.sendNow') }}
            </UiButton>
          </div>
        </div>
        <p v-if="!can('campaigns.campaigns.send')" class="text-end text-caption text-muted">{{ t('campaigns.review.noSend') }}</p>
      </form>
    </template>
  </UiPage>
</template>
