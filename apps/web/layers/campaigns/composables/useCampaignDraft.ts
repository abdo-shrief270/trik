import type { InjectionKey } from 'vue'
import type { components } from '~/types/api'
import { formatUsd } from '../../analytics/utils/reports'
import { fillBody, idempotencyKeeper, type TemplateSupport } from '../../inbox/utils/templates'
import {
  campaignError, campaignTemplates, canOpenStep, draftFromCampaign, draftPayload, draftProblems, emptyDraft, estimate, saveAction, scheduleInstant, sendBlockers, splitSummary,
  type CampaignCategory, type CampaignPreview, type DraftPayload, type SendMode, type WizardStep,
} from '../utils/campaigns'

type Template = components['schemas']['Template']
type WaNumber = components['schemas']['WhatsAppNumber']
export type TemplateChoice = { template: Template; category: CampaignCategory; support: TemplateSupport }

/**
 * A new campaign (W31): the draft, saved by itself as soon as it can be (its id goes in the address, so a reload
 * resumes it), who would receive it and what it would cost (both from the API's preview), and the send.
 *
 * Nothing is sent by one tap: `send()` saves what changed, asks the API again who receives it and what it costs, and
 * then asks the seller with those numbers. One Idempotency-Key per attempt: "Try again" never sends twice.
 */
export function useCampaignDraft() {
  const { t, locale } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const toast = useToast()
  const confirm = useConfirm()
  const session = useSessionStore()

  const query = (k: string) => (typeof route.query[k] === 'string' && route.query[k] ? (route.query[k] as string) : null)
  const step = ref<WizardStep>('template')
  const draft = reactive(emptyDraft())
  const campaignId = ref<string | null>(query('id'))
  const saved = ref<DraftPayload | null>(null)
  const savedAt = ref<string | null>(null)
  const preview = ref<CampaignPreview | null>(null)
  const attempted = ref(false)
  const stepError = ref<{ text: string; whatsapp?: boolean; billing?: boolean; budget?: boolean; retry?: boolean } | null>(null)
  /** The page cannot be used at all: Campaigns is off for the workspace (404), or the draft is gone. */
  const fatal = ref<ApiError | null>(null)
  const booting = ref(true)

  // ---- the number and its templates ---------------------------------------------------------------------------------
  const numbers = ref<WaNumber[]>([])
  const numbersState = ref<'loading' | 'ready' | 'error'>('loading')
  const templates = shallowRef<Template[]>([])
  const templatesState = ref<'idle' | 'loading' | 'ready' | 'error' | 'forbidden'>('idle')
  const loadError = ref<ApiError | null>(null)
  const problemOf = (e: unknown) => (e instanceof ApiError ? e : new ApiError(toProblem(0, null)))

  const choices = computed<TemplateChoice[]>(() => campaignTemplates(templates.value))
  const chosen = computed(() => choices.value.find((c) => c.template.name === draft.template?.name && c.template.language === draft.template?.language) ?? null)
  const support = computed(() => (chosen.value?.support.ok ? chosen.value.support : null))
  const message = computed(() => (support.value ? { header: support.value.header, body: fillBody(support.value.body, draft.values), footer: support.value.footer, buttons: support.value.buttons } : null))
  const category = computed(() => chosen.value?.category ?? preview.value?.purpose ?? null)

  async function loadNumbers() {
    numbersState.value = 'loading'
    try {
      const all = (await call(useApi().GET('/whatsapp/numbers', { params: inWorkspace() }))).data ?? []
      numbers.value = all.filter((n) => n.status === 'active' && n.id)
      if (!draft.numberId && numbers.value.length === 1) draft.numberId = numbers.value[0]!.id ?? ''
      numbersState.value = 'ready'
    } catch (e) {
      loadError.value = problemOf(e)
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
      if (support.value) draft.count = support.value.count
      // its template is no longer one a campaign can send (paused, removed, a kind this screen can't fill): choose again
      else if (draft.template) draft.template = null
    } catch (e) {
      if (draft.numberId !== number) return
      templatesState.value = e instanceof ApiError && e.status === 403 ? 'forbidden' : 'error'
      loadError.value = problemOf(e)
    }
  }
  watch(() => draft.numberId, (now, before) => {
    if (before && now !== before) draft.template = null
    void loadTemplates()
  })
  function choose(c: TemplateChoice) {
    if (!c.support.ok) return
    const same = draft.template?.name === c.template.name && draft.template?.language === c.template.language
    draft.template = { name: c.template.name ?? '', language: c.template.language ?? '' }
    draft.count = c.support.count
    if (!same) draft.values = Array.from({ length: c.support.count }, () => '')
    stepError.value = null
  }

  // ---- what is missing, and saving by itself ------------------------------------------------------------------------
  // until the templates are here, how many values the message takes is unknown: not complete yet
  const problems = computed(() => { const p = draftProblems(draft); return !p.length && !support.value ? (['template'] as ReturnType<typeof draftProblems>) : p })
  const payload = computed(() => (problems.value.length ? null : draftPayload(draft)))
  const dirty = computed(() => !payload.value || JSON.stringify(payload.value) !== JSON.stringify(saved.value))
  const fieldError = (p: 'name' | 'number' | 'template' | 'values') => {
    if (p === 'name' && problems.value.includes('name-long')) return t('campaigns.wizard.problem.name-long')
    return attempted.value && problems.value.includes(p) ? t(`campaigns.wizard.problem.${p}`) : undefined
  }
  const canOpen = (s: WizardStep) => canOpenStep(s, { saved: !!campaignId.value && !!saved.value, preview: !!preview.value, dirty: dirty.value })

  const busy = ref(false)
  let running: Promise<boolean> | null = null
  let timer: ReturnType<typeof setTimeout> | undefined

  async function loadPreview() {
    const id = campaignId.value
    if (!id) return
    const data = (await call(useApi().POST('/campaigns/{campaign}/preview', { params: { ...inWorkspace(), path: { campaign: id } } }))).data
    if (campaignId.value === id) preview.value = data
  }
  /** Saves what changed and asks who would receive it. One save at a time; edits made meanwhile are saved right after. */
  function save(): Promise<boolean> {
    clearTimeout(timer)
    running ??= (async () => {
      busy.value = true
      stepError.value = null
      try {
        while (payload.value && dirty.value) {
          const body = payload.value
          if (saveAction(campaignId.value, saved.value, body) === 'create') {
            const created = (await call(useApi().POST('/campaigns', { params: inWorkspace(), body }))).data
            campaignId.value = created.id
            await router.replace({ query: { id: created.id } })
          } else {
            await call(useApi().PATCH('/campaigns/{campaign}', { params: { ...inWorkspace(), path: { campaign: campaignId.value! } }, body }))
          }
          saved.value = body
          savedAt.value = new Date().toISOString()
        }
        if (!payload.value) return false
        await loadPreview()
        return true
      } catch (e) {
        await explain(e)
        return false
      } finally {
        busy.value = false
        running = null
      }
    })()
    return running
  }
  watch(payload, (now, before) => {
    clearTimeout(timer)
    if (booting.value || !now || !dirty.value || JSON.stringify(now) === JSON.stringify(before)) return
    timer = setTimeout(() => void save(), 900)
  })
  onScopeDispose(() => clearTimeout(timer))

  /** Shows a refusal in the seller's words and does what it asks for (stale templates, a moved audience, a new state). */
  async function explain(e: unknown) {
    if (!(e instanceof ApiError)) return void (stepError.value = { text: t('errors.generic'), retry: true })
    const err = campaignError(e.problem)
    stepError.value = { text: t(err.key, err.params ?? {}), whatsapp: e.code === 'number-disconnected', billing: err.effect === 'billing', budget: err.effect === 'budget', retry: err.effect === null }
    if (err.effect === 'templates') {
      draft.template = null
      step.value = 'template'
      void loadTemplates()
    } else if (err.effect === 'preview' || err.effect === 'budget') {
      // the audience, the limit or the month's spend moved: show where things stand now
      await loadPreview().catch(() => {})
    } else if (e.code === 'campaign-state' && campaignId.value) {
      // sent or cancelled from another tab: this is no longer a draft
      toast.info(t(err.key))
      await navigateTo(`/campaigns/${campaignId.value}`, { replace: true })
    }
  }

  // ---- moving between the steps (a phone) ---------------------------------------------------------------------------
  async function go(to: WizardStep) {
    step.value = to
    await nextTick()
    document.querySelector<HTMLElement>(`[data-step="${to}"] h2`)?.focus()
  }
  /** "Next" on a phone: the message is saved first; the later steps open once the numbers are known. */
  async function forward(to: WizardStep) {
    attempted.value = true
    if (problems.value.length) return
    if ((dirty.value || !preview.value) && !(await save())) return
    if (canOpen(to)) await go(to)
  }

  // ---- when, and the send -------------------------------------------------------------------------------------------
  const mode = ref<SendMode>('now')
  const date = ref('')
  const time = ref('')
  const sendAttempted = ref(false)
  const sending = ref(false)
  const keys = idempotencyKeeper()
  const schedule = computed(() => scheduleInstant(date.value, time.value, Date.now()))
  const scheduleError = computed(() => (mode.value === 'later' && sendAttempted.value && !schedule.value.ok ? t(`campaigns.review.schedule.${schedule.value.reason}`) : undefined))
  const blockers = computed(() => (preview.value ? sendBlockers(preview.value, mode.value) : []))
  // "send now" over what is left today: part 1 now, the rest on the next days (null when it all goes today)
  const split = computed(() => (preview.value && mode.value === 'now' ? splitSummary(preview.value) : null))
  const num = (n: number) => formatNumber(n, locale.value)
  const eta = computed(() => { const e = estimate(preview.value?.estimated_seconds ?? 0); return t(`campaigns.estimate.${e.unit}`, { n: num(e.n) }) })
  /** When it starts, in words; empty while the time is not chosen. */
  const startsAt = computed(() => {
    const p = preview.value
    if (mode.value === 'later') return schedule.value.ok ? formatDateTime(schedule.value.iso, locale.value) : ''
    return p?.deferred_for_quiet_hours ? formatDateTime(p.starts_at, locale.value, p.quiet_hours.timezone) : t('campaigns.compose.now')
  })

  async function send() {
    attempted.value = true
    sendAttempted.value = true
    if (sending.value || session.suspended) return
    if (problems.value.length) return void go('template')
    if (mode.value === 'later' && !schedule.value.ok) return void go('when')
    // taken before anything else: a double click (or Enter twice) must not queue two dialogs, i.e. two sends
    sending.value = true
    try {
      // the numbers in the question are the ones of this moment, not of when the page was opened
      if (!(await save())) return
      const p = preview.value
      const id = campaignId.value
      if (!p || !id || blockers.value.length) return
      const at = mode.value === 'later' ? schedule.value : null
      if (at && !at.ok) return
      const cost = p.cost_estimate ? ` ${t('campaigns.review.confirm.cost', { cost: formatUsd(p.cost_estimate.cost_micros, locale.value) })}` : ''
      const ok = await confirm({
        title: t(at ? 'campaigns.review.confirm.laterTitle' : 'campaigns.review.confirm.nowTitle', { n: num(p.audience_count) }),
        body: (at ? t('campaigns.review.confirm.laterBody', { at: startsAt.value }) : p.deferred_for_quiet_hours ? t('campaigns.review.confirm.deferredBody', { at: startsAt.value }) : t('campaigns.review.confirm.nowBody')) + cost,
        confirmLabel: t(at ? 'campaigns.review.schedule.action' : 'campaigns.review.sendNow'),
      })
      if (!ok) return
      const body = at?.ok ? { schedule_at: at.iso } : {}
      // one key per attempt: pressing "Try again" after a timeout can never start the campaign twice
      const key = keys.keyFor({ id, ...body })
      const sent = (await call(useApi().POST('/campaigns/{campaign}/send', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { campaign: id } }, body }))).data
      keys.reset()
      toast.success(t(sent.deferred_for_quiet_hours ? 'campaigns.toast.deferred' : at ? 'campaigns.toast.scheduled' : 'campaigns.toast.sending'))
      await navigateTo(`/campaigns/${id}`, { replace: true })
    } catch (e) {
      await explain(e)
    } finally {
      sending.value = false
    }
  }

  // ---- start: the numbers, and the draft being resumed --------------------------------------------------------------
  async function boot() {
    clearTimeout(timer)
    booting.value = true
    fatal.value = null
    const asked = campaignId.value
    Object.assign(draft, emptyDraft(), { segmentId: query('segment') ?? undefined })
    saved.value = null
    savedAt.value = null
    preview.value = null
    attempted.value = sendAttempted.value = false
    stepError.value = null
    step.value = 'template'
    mode.value = 'now'
    try {
      if (asked) {
        const c = (await call(useApi().GET('/campaigns/{campaign}', { params: { ...inWorkspace(), path: { campaign: asked } } }))).data
        if (campaignId.value !== asked) return
        if (c.status !== 'draft') return void (await navigateTo(`/campaigns/${c.id}`, { replace: true }))
        Object.assign(draft, draftFromCampaign(c))
        saved.value = draftPayload(draft)
        savedAt.value = c.updated_at
      } else {
        // the flag is checked by the cheapest read, so a workspace without Campaigns is told before filling the form
        await call(useApi().GET('/campaigns', { params: { ...inWorkspace(), query: { per_page: 1 } } }))
      }
      // choosing the number (here, or the only one there is) loads its templates: see the watcher above
      await loadNumbers()
      if (asked) await loadPreview().catch(() => {}) // the numbers can be asked for again on the page
    } catch (e) {
      if (campaignId.value === asked) fatal.value = problemOf(e)
    } finally {
      if (campaignId.value === asked) booting.value = false
    }
  }
  watch(() => session.workspaceId, (now, before) => {
    if (before && now !== before) return void navigateTo('/campaigns')
    void boot()
  }, { immediate: true })
  // "New campaign" (or a segment) in the side panel while a draft is open: a fresh page, not the old draft under a new address
  watch(() => [route.path, query('id'), query('segment')] as const, ([path, id, segment], before) => {
    if (path !== '/campaigns/new' || (id === campaignId.value && (id || segment === before[2]))) return
    campaignId.value = id
    void boot()
  })

  return {
    step, draft, campaignId, savedAt, preview, attempted, stepError, fatal, booting, numbers, numbersState, templatesState, loadError, choices, chosen, support, message, category,
    problems, dirty, busy, mode, date, time, schedule, scheduleError, blockers, split, eta, startsAt, sending,
    fieldError, canOpen, choose, loadNumbers, loadTemplates, save, go, forward, send, boot,
  }
}

export type CampaignDraft = ReturnType<typeof useCampaignDraft>
/** The page provides its draft to the sections, the preview and the checklist. */
export const CAMPAIGN_DRAFT: InjectionKey<CampaignDraft> = Symbol('campaign-draft')
export const useCampaignDraftContext = () => inject(CAMPAIGN_DRAFT)!
