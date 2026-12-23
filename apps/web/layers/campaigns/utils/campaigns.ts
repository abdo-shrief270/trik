/**
 * Pure logic of the Campaigns screens (list, wizard, detail), tested in tests/unit/campaigns.spec.ts.
 * API: packages/contracts/openapi/trik.v1.yaml, tag Campaigns (#123).
 */
import type { components } from '~/types/api'
import { problemMessageKey, type ApiProblem } from '../../../app/utils/problem'
import { billingRequiredReason } from '../../billing/utils/billing'
import { cleanValue, isApproved, templateSupport, type TemplateLike, type TemplateSupport } from '../../inbox/utils/templates'

export type Campaign = components['schemas']['Campaign']
export type CampaignStatus = components['schemas']['CampaignStatus']
export type CampaignPreview = components['schemas']['CampaignPreview']
export type BroadcastStats = components['schemas']['BroadcastStats']
export type ConsentPurpose = components['schemas']['ConsentPurpose']
export type CampaignResultSummary = components['schemas']['CampaignResultSummary']
type Tone = 'neutral' | 'indigo' | 'info' | 'success' | 'warning' | 'danger'
type ChipTone = 'ok' | 'warn' | 'bad' | 'info' | 'mute' | 'out' | 'trik'

export const CAMPAIGN_STATUSES: readonly CampaignStatus[] = ['draft', 'scheduled', 'sending', 'completed', 'cancelled', 'failed']
export const isCampaignStatus = (v: unknown): v is CampaignStatus => typeof v === 'string' && (CAMPAIGN_STATUSES as readonly string[]).includes(v)

/** The chip colour of a state. "Completed" is green (success on light), never lime. */
export function campaignTone(status: CampaignStatus): Tone {
  return ({ draft: 'neutral', scheduled: 'info', sending: 'indigo', completed: 'success', cancelled: 'neutral', failed: 'danger' } as const)[status]
}

/** The same states as square chips (W30, W32): a draft is outlined, sending and scheduled are info, sent is green. Never `trik` (lime means "confirmed"). */
export function campaignChip(status: CampaignStatus): ChipTone {
  return ({ draft: 'out', scheduled: 'info', sending: 'info', completed: 'ok', cancelled: 'mute', failed: 'bad' } as const)[status]
}

/** The side panel's order (W30): what is going out first, then what waits, what went, and what never did. */
export const SIDE_STATUSES: readonly CampaignStatus[] = ['sending', 'scheduled', 'completed', 'draft', 'cancelled', 'failed']

/** A draft, a scheduled and a sending campaign can be cancelled; one that ended cannot (409 `campaign-state`). */
export const canCancel = (status: CampaignStatus) => status === 'draft' || status === 'scheduled' || status === 'sending'

// ---------------------------------------------------------------------------------------------------------------
// Templates a campaign can send
// ---------------------------------------------------------------------------------------------------------------

export type CampaignCategory = 'marketing' | 'utility'
export const campaignCategory = (t: TemplateLike): CampaignCategory | null => {
  const c = (t.category ?? '').toLowerCase()
  return c === 'marketing' || c === 'utility' ? c : null
}

/**
 * The number's templates a campaign may use: approved, MARKETING or UTILITY (authentication never goes out in a
 * campaign). The ones this screen can fill in come first, then by name.
 */
export function campaignTemplates<T extends TemplateLike>(list: readonly T[]): { template: T; category: CampaignCategory; support: TemplateSupport }[] {
  return list
    .filter(isApproved)
    .flatMap((template) => {
      const category = campaignCategory(template)
      return category ? [{ template, category, support: templateSupport(template) }] : []
    })
    .sort((a, b) => Number(!a.support.ok) - Number(!b.support.ok) || (a.template.name ?? '').localeCompare(b.template.name ?? ''))
}

// ---------------------------------------------------------------------------------------------------------------
// The wizard: message → audience → when → review (one page of sections on a desktop, one step a screen on a phone)
// ---------------------------------------------------------------------------------------------------------------

export const WIZARD_STEPS = ['template', 'audience', 'schedule', 'review'] as const
export type WizardStep = (typeof WIZARD_STEPS)[number]

export interface WizardDraft {
  name: string
  numberId: string
  template: { name: string; language: string } | null
  /** How many {{n}} the template's body has, and the value of each (the same for every customer). */
  count: number
  values: string[]
  /** A dynamic segment (the `crm` feature) narrowing the audience; null or absent: everyone who may receive it. */
  segmentId?: string | null
}

export const emptyDraft = (): WizardDraft => ({ name: '', numberId: '', template: null, count: 0, values: [] })

export type DraftProblem = 'name' | 'name-long' | 'number' | 'template' | 'values'

/** What still stops the first step ("Next" names them instead of failing on the server). */
export function draftProblems(d: WizardDraft): DraftProblem[] {
  const out: DraftProblem[] = []
  const name = d.name.trim()
  if (!name) out.push('name')
  else if (name.length > 120) out.push('name-long')
  if (!d.numberId) out.push('number')
  if (!d.template) out.push('template')
  else if (Array.from({ length: d.count }, (_, i) => cleanValue(d.values[i] ?? '')).some((v) => !v)) out.push('values')
  return out
}

export interface DraftPayload {
  name: string
  number_id: string
  template: { name: string; language: string; components: { type: 'body'; parameters: { type: 'text'; text: string }[] }[] }
  segment_id?: string | null
}

/**
 * The body of POST /campaigns and PATCH /campaigns/{id}. Call only when `draftProblems` is empty. `segment_id` is
 * sent only where segments can be picked (`segments`: the `crm` feature is on and the member may see them): the API
 * answers 422 to it elsewhere, and a draft made there keeps its segment untouched.
 */
export function draftPayload(d: WizardDraft, options: { segments?: boolean } = {}): DraftPayload {
  const parameters = Array.from({ length: d.count }, (_, i) => ({ type: 'text' as const, text: cleanValue(d.values[i] ?? '') }))
  return {
    name: d.name.trim(),
    number_id: d.numberId,
    template: { name: d.template?.name ?? '', language: d.template?.language ?? '', components: d.count > 0 ? [{ type: 'body', parameters }] : [] },
    ...(options.segments ? { segment_id: d.segmentId || null } : {}),
  }
}

/** Leaving the first step: create the draft, update it when something changed, or nothing (going back and forth). */
export function saveAction(id: string | null, saved: DraftPayload | null, next: DraftPayload): 'create' | 'update' | 'none' {
  if (!id) return 'create'
  return saved && JSON.stringify(saved) === JSON.stringify(next) ? 'none' : 'update'
}

/** A saved draft back into the form (resuming `/campaigns/new?id=`). Only text body values are read. */
export function draftFromCampaign(c: Pick<Campaign, 'name' | 'number_id' | 'template'> & { audience?: Pick<Campaign['audience'], 'segment_id'> }): WizardDraft {
  const body = (c.template.components ?? []).find((p) => String(p.type).toLowerCase() === 'body')
  const params = Array.isArray(body?.parameters) ? (body.parameters as Record<string, unknown>[]) : []
  const values = params.map((p) => (typeof p.text === 'string' ? p.text : ''))
  return { name: c.name, numberId: c.number_id, template: { name: c.template.name, language: c.template.language }, count: values.length, values, ...(c.audience ? { segmentId: c.audience.segment_id ?? null } : {}) }
}

/** Which steps can be opened: the audience needs a saved draft; when to send and the review need its preview. */
export function canOpenStep(step: WizardStep, state: { saved: boolean; preview: boolean; dirty: boolean }): boolean {
  if (step === 'template') return true
  if (!state.saved || state.dirty) return false
  return step === 'audience' ? true : state.preview
}

export function stepAfter(step: WizardStep): WizardStep | null {
  return WIZARD_STEPS[WIZARD_STEPS.indexOf(step) + 1] ?? null
}
export function stepBefore(step: WizardStep): WizardStep | null {
  return WIZARD_STEPS[WIZARD_STEPS.indexOf(step) - 1] ?? null
}

export type SendMode = 'now' | 'later'
export type SendBlocker = 'campaign-audience-empty' | 'broadcast-daily-cap' | 'message-budget-reached'

/**
 * What stops "Send" on the review step. Nobody to send to stops both modes. The daily limit stops it only when it is
 * 0 (`problems` from the preview): a campaign bigger than what is left today sends what fits and the rest on the next
 * days, in parts (`splitSummary`).
 */
export function sendBlockers(preview: Pick<CampaignPreview, 'audience_count' | 'problems'>, _mode: SendMode): SendBlocker[] {
  const out: SendBlocker[] = []
  if (preview.audience_count <= 0 || preview.problems.includes('campaign-audience-empty')) out.push('campaign-audience-empty')
  if (preview.problems.includes('broadcast-daily-cap')) out.push('broadcast-daily-cap')
  // the message budget stops marketing at 100% and this campaign would pass it (#136): said before the send, not after
  if (preview.problems.includes('message-budget-reached')) out.push('message-budget-reached')
  return out
}

/** Where the daily limit comes from, for the line under it (`campaigns.review.capSource.*`). */
export type CapSource = 'override' | 'plan' | 'default' | 'meta_tier'
export function capSourceKey(source: CapSource): string {
  return `campaigns.review.capSource.${source}`
}

/** How "send now" splits (null when it all goes today or nothing can go). */
export function splitSummary(preview: Pick<CampaignPreview, 'split' | 'audience_count'>): { parts: number; first: number; perDay: number; lastAt: string } | null {
  const s = preview.split
  if (!s || s.parts <= 1 || preview.audience_count <= 0) return null
  return { parts: s.parts, first: s.first_part, perDay: s.per_day, lastAt: s.last_part_at }
}

/**
 * A campaign sent in parts: "part 1 of 2", and whether the rest is still waiting (`next_at`) so the seller can
 * cancel it. Null when it went out in one go.
 */
export function partsState(c: Pick<Campaign, 'status' | 'parts'>): { current: number; total: number; waiting: number; nextAt: string | null; cancelled: boolean } | null {
  const p = c.parts
  if (!p || p.total <= 1) return null
  return { current: p.current, total: p.total, waiting: p.remaining_recipients, nextAt: c.status === 'sending' ? p.next_at : null, cancelled: !!p.remaining_cancelled_at }
}

/** The remaining parts can be cancelled while the campaign is sending and some are left. */
export function canCancelRemaining(c: Pick<Campaign, 'status' | 'parts'>): boolean {
  return c.status === 'sending' && (c.parts?.remaining_recipients ?? 0) > 0
}

export const MAX_SCHEDULE_DAYS = 30
export type ScheduleProblem = 'missing' | 'invalid' | 'past' | 'too-far'

/** The instant of a date (`YYYY-MM-DD`) and time (`HH:MM`) picked on this device: in the future, at most 30 days ahead. */
export function scheduleInstant(date: string, time: string, now: number): { ok: true; iso: string } | { ok: false; reason: ScheduleProblem } {
  if (!date || !time) return { ok: false, reason: 'missing' }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || !/^\d{2}:\d{2}$/.test(time)) return { ok: false, reason: 'invalid' }
  const at = new Date(`${date}T${time}:00`).getTime()
  if (!Number.isFinite(at)) return { ok: false, reason: 'invalid' }
  if (at <= now) return { ok: false, reason: 'past' }
  if (at > now + MAX_SCHEDULE_DAYS * 86_400_000) return { ok: false, reason: 'too-far' }
  return { ok: true, iso: new Date(at).toISOString() }
}

/** "About 3 minutes": the unit and the rounded number for `campaigns.estimate.<unit>`. */
export function estimate(seconds: number): { unit: 'moment' | 'minutes' | 'hours'; n: number } {
  if (!(seconds >= 60)) return { unit: 'moment', n: 0 }
  if (seconds < 3600) return { unit: 'minutes', n: Math.ceil(seconds / 60) }
  return { unit: 'hours', n: Math.round((seconds / 3600) * 10) / 10 }
}

// ---------------------------------------------------------------------------------------------------------------
// The detail page: counters, funnel, polling
// ---------------------------------------------------------------------------------------------------------------

export interface FunnelStep {
  id: 'sent' | 'delivered' | 'read'
  count: number
  /** Share of the whole audience (0–1), null with no audience. */
  share: number | null
}

/** Sent → delivered → read, each "at least" that far (`stats.reached`), as shares of the audience. */
export function funnel(stats: BroadcastStats | null | undefined): FunnelStep[] {
  const total = stats?.total ?? 0
  const share = (n: number) => (total > 0 ? Math.min(1, n / total) : null)
  return (['sent', 'delivered', 'read'] as const).map((id) => {
    const count = stats?.reached?.[id] ?? 0
    return { id, count, share: share(count) }
  })
}

/** How much of the audience has been handled (no longer queued), 0–1; null before it starts. */
export function sendProgress(stats: BroadcastStats | null | undefined): number | null {
  if (!stats || stats.total <= 0) return null
  return Math.min(1, Math.max(0, (stats.total - stats.queued) / stats.total))
}

export const POLL = {
  /** While messages go out. */
  sending: 3000,
  /** Scheduled and due within two minutes (it starts within a minute of its time). */
  startingSoon: 5000,
  scheduled: 30_000,
  /** After the end, while delivery and read receipts still arrive. */
  settling: 15_000,
  settleFor: 15 * 60_000,
  /** Failed refreshes in a row before the page stops asking and says so. */
  maxFailures: 5,
} as const

/**
 * When to ask for the campaign again, in ms; null: stop.
 *  - `sending`: every 3 s. `scheduled`: every 30 s, every 5 s once it is due.
 *  - `completed` / `cancelled`: for 15 minutes, while receipts can still move the funnel (something was sent and
 *    not everything sent was read).
 *  - `draft` and `failed` never change by themselves.
 */
export function pollDelay(c: Pick<Campaign, 'status' | 'schedule_at' | 'completed_at' | 'cancelled_at' | 'stats'> | null | undefined, now: number): number | null {
  if (!c) return null
  if (c.status === 'sending') return POLL.sending
  if (c.status === 'scheduled') {
    const at = c.schedule_at ? Date.parse(c.schedule_at) : Number.NaN
    return Number.isFinite(at) && at - now <= 120_000 ? POLL.startingSoon : POLL.scheduled
  }
  if (c.status === 'completed' || c.status === 'cancelled') {
    const ended = Date.parse((c.status === 'completed' ? c.completed_at : c.cancelled_at) ?? '')
    const sent = c.stats?.reached?.sent ?? 0
    const read = c.stats?.reached?.read ?? 0
    if (Number.isFinite(ended) && now - ended < POLL.settleFor && sent > 0 && read < sent) return POLL.settling
  }
  return null
}

/**
 * The poller's next step. It stops (null) when the tab is hidden (it resumes when the tab shows again), after
 * `POLL.maxFailures` failed refreshes in a row (the page offers "Refresh"), or when `pollDelay` says so. A failed
 * refresh backs off: the usual delay times the number of failures.
 */
export function nextPoll(c: Parameters<typeof pollDelay>[0], now: number, state: { failures: number; visible: boolean }): number | null {
  if (!state.visible || state.failures >= POLL.maxFailures) return null
  const delay = pollDelay(c, now)
  return delay === null ? null : delay * (state.failures + 1)
}

/** A refresh that failed for good: the campaign is gone (404) or not ours to see (403). No point asking again. */
export const isFinalPollError = (status: number) => status === 403 || status === 404

// ---------------------------------------------------------------------------------------------------------------
// Problems, in the seller's words
// ---------------------------------------------------------------------------------------------------------------

/** Why a campaign that was due to start did not (`failure.code`): i18n `campaigns.failure.<code>`. */
export const FAILURE_CODES = ['broadcast-daily-cap', 'template-not-approved', 'template-category-not-allowed', 'number-disconnected', 'campaign-audience-empty', 'message-budget-reached'] as const
export function failureKey(code: string | null | undefined): string {
  return (FAILURE_CODES as readonly string[]).includes(code ?? '') ? `campaigns.failure.${code}` : 'campaigns.failure.other'
}

/** Problem codes of the Campaigns and consent endpoints this app has its own copy for (`campaigns.errors.<code>`). */
export const CAMPAIGN_ERROR_CODES = [
  'template-not-approved', 'template-category-not-allowed', 'templates-unavailable', 'broadcast-daily-cap', 'campaign-audience-empty', 'campaign-no-remaining-parts',
  'campaign-state', 'number-disconnected', 'import-too-large', 'missing-permission', 'message-budget-reached',
  'idempotency-in-progress', 'idempotency-key-reused', 'idempotency-replay-unavailable', 'idempotency-budget-exceeded',
] as const

export interface CampaignError {
  key: string
  params?: Record<string, number>
  /**
   * What the screen should do besides showing the message: fetch the templates again (ours are stale), ask for the
   * preview again (the audience or the cap moved), load the campaign again (its state changed elsewhere), or offer
   * the way to the billing page (402 `billing-required`: the plan has to be sorted out first), or ask for the preview
   * again and offer the way to the budget (403 `message-budget-reached`: the budget stops marketing, #136).
   */
  effect: 'templates' | 'preview' | 'campaign' | 'billing' | 'budget' | null
}

/**
 * Every refusal of the Campaigns and consent endpoints as an i18n key (Arabic and English copy under
 * `campaigns.errors.*`), falling back to the app-wide messages by status.
 */
export function campaignError(p: ApiProblem): CampaignError {
  const own = (code: string, effect: CampaignError['effect'] = null, params?: Record<string, number>): CampaignError => ({ key: `campaigns.errors.${code}`, params, effect })
  switch (p.code) {
    case 'template-not-approved': return own(p.code, 'templates')
    case 'template-category-not-allowed': return own(p.code, 'templates')
    case 'templates-unavailable': return p.retryAfter ? own('templates-unavailable-wait', null, { s: p.retryAfter }) : own(p.code)
    case 'broadcast-daily-cap': return own(p.code, 'preview')
    case 'campaign-audience-empty': return own(p.code, 'preview')
    case 'campaign-state': return own(p.code, 'campaign')
    case 'campaign-no-remaining-parts': return own(p.code, 'campaign')
    case 'number-disconnected': return own(p.code, 'campaign')
    case 'message-budget-reached': return own(p.code, 'budget')
    case 'billing-required': return own(`billing-required-${billingRequiredReason(p.reason)}`, 'billing')
    case 'import-too-large':
    case 'missing-permission':
    case 'idempotency-in-progress':
    case 'idempotency-key-reused':
    case 'idempotency-replay-unavailable':
    case 'idempotency-budget-exceeded':
      return own(p.code)
  }
  if (p.status === 422) {
    const fields = Object.keys(p.errors ?? {})
    const has = (name: string) => fields.some((f) => f === name || f.startsWith(`${name}.`))
    if (has('schedule_at')) return own('schedule-invalid')
    if (has('number_id')) return own('number-invalid', 'campaign')
    if (has('template')) return own('template-invalid', 'templates')
    if (has('name')) return own('name-invalid')
    if (has('file')) return own('file-invalid')
    if (has('attested')) return own('attestation-required')
    return own('validation-failed')
  }
  if (p.status === 413) return own('file-invalid')
  if (p.status === 404) return own('not-found', 'campaign')
  return { key: problemMessageKey(p), effect: null }
}

/** Every key `campaignError` can answer under `campaigns.errors` (the locale test checks both languages have them). */
export const CAMPAIGN_ERROR_KEYS = [
  ...CAMPAIGN_ERROR_CODES, 'templates-unavailable-wait', 'schedule-invalid', 'number-invalid', 'template-invalid', 'name-invalid', 'file-invalid',
  'attestation-required', 'validation-failed', 'not-found',
  'billing-required-trial-ended', 'billing-required-payment-overdue', 'billing-required-cancelled', 'billing-required-other',
] as const

// ---------------------------------------------------------------------------------------------------------------
// The list's numbers (W30), "Before it goes" (W31), failures (W32)
// ---------------------------------------------------------------------------------------------------------------

/**
 * The four tiles above the list, from the campaigns started in the period (GET /analytics/campaigns: at most 100,
 * `capped` says the period has more). The read rate is of delivered messages; null with nothing delivered.
 */
export function listTotals(rows: readonly Pick<CampaignResultSummary, 'delivered' | 'read' | 'failed' | 'cost_micros'>[]): { delivered: number; readRate: number | null; failed: number; costMicros: number; capped: boolean } {
  const sum = (k: 'delivered' | 'read' | 'failed' | 'cost_micros') => rows.reduce((a, r) => a + (r[k] ?? 0), 0)
  const delivered = sum('delivered')
  return { delivered, readRate: delivered > 0 ? Math.min(1, sum('read') / delivered) : null, failed: sum('failed'), costMicros: sum('cost_micros'), capped: rows.length >= 100 }
}

export type CheckState = 'ok' | 'warn' | 'stop' | 'wait'
export interface CheckRow { id: 'template' | 'customers' | 'starts' | 'limit' | 'cost'; state: CheckState }

/**
 * "Before it goes": what must be true before the send button works, in reading order. `wait`: not known yet (the
 * draft is not saved, or it changed since the count). `stop` rows are the preview's own refusals (`sendBlockers`).
 */
export function sendChecklist(input: { template: boolean; preview: Pick<CampaignPreview, 'audience_count' | 'problems' | 'daily_cap' | 'deferred_for_quiet_hours' | 'cost_estimate'> | null; mode: SendMode; scheduleOk: boolean }): CheckRow[] {
  const p = input.preview
  const blockers = p ? sendBlockers(p, input.mode) : []
  return [
    { id: 'template', state: input.template ? 'ok' : 'wait' },
    { id: 'customers', state: !p ? 'wait' : blockers.includes('campaign-audience-empty') ? 'stop' : 'ok' },
    { id: 'starts', state: !p ? 'wait' : input.mode === 'later' ? (input.scheduleOk ? 'ok' : 'wait') : p.deferred_for_quiet_hours ? 'warn' : 'ok' },
    { id: 'limit', state: !p ? 'wait' : blockers.includes('broadcast-daily-cap') ? 'stop' : p.daily_cap.fits ? 'ok' : 'warn' },
    { id: 'cost', state: !p ? 'wait' : blockers.includes('message-budget-reached') ? 'stop' : p.cost_estimate?.budget?.exceeds ? 'warn' : 'ok' },
  ]
}

/** Why messages failed, as GET /campaigns/{campaign}/failures groups them. */
export const FAILURE_CAUSES = ['not_on_whatsapp', 'marketing_limit', 'opted_out', 'window_closed', 'rate_limit', 'template', 'media', 'account', 'blocked', 'not_sent', 'other'] as const
export type FailureCause = (typeof FAILURE_CAUSES)[number]
export const failureCause = (cause: string | null | undefined): FailureCause => ((FAILURE_CAUSES as readonly string[]).includes(cause ?? '') ? (cause as FailureCause) : 'other')

/** Where "what to do" about a cause leads, when it leads somewhere: the customers, the templates, or WhatsApp settings. */
export function failureLink(cause: FailureCause): 'customers' | 'whatsapp' | null {
  if (cause === 'not_on_whatsapp') return 'customers'
  return cause === 'template' || cause === 'media' || cause === 'account' ? 'whatsapp' : null
}

/** The share of each consent answer for the bar (W33), in percent of all customers; zeros with no customers. */
export function consentShares(row: { granted: number; revoked: number; unknown: number } | null | undefined): { granted: number; revoked: number; unknown: number } {
  const total = (row?.granted ?? 0) + (row?.revoked ?? 0) + (row?.unknown ?? 0)
  if (!row || total <= 0) return { granted: 0, revoked: 0, unknown: 0 }
  const pct = (n: number) => Math.round((n / total) * 1000) / 10
  return { granted: pct(row.granted), revoked: pct(row.revoked), unknown: pct(row.unknown) }
}
