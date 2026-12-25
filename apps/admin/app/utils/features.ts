/**
 * Pure logic of the feature flag screens (H21 to H25), tested in tests/unit/features.spec.ts: the areas features are
 * listed under, what a rule means in words, the rollout steps, the change a form asks for, and the plan matrix's
 * changes. The API decides who has a feature; nothing here guesses a result, it only says what the API answered.
 */
import type { components } from '../types/api'
import { toWesternDigits } from '../../../web/layers/ui/utils/format'
import { addDays, cairoDay } from './time'

export type Feature = components['schemas']['AdminFeature']
export type FeatureChange = components['schemas']['AdminFeatureChange']
export type FeatureChangeInput = components['schemas']['AdminFeatureChangeInput']
export type FeatureEffect = components['schemas']['AdminFeatureEffect']
export type FeatureFlag = components['schemas']['AdminFeatureFlag']
export type FeatureState = Feature['state']
export type Stage = NonNullable<Feature['stage']>
export type SellerView = Feature['seller_view']

export const FEATURE_STATES = ['off', 'picked', 'plans', 'everyone'] as const
export const STAGES = ['internal', 'pilot', 'beta', 'live'] as const
export const SELLER_VIEWS = ['hidden', 'locked', 'coming_soon'] as const

/** The areas on screen, in order. A key the API adds later falls in `other`: a feature is never left out of the list. */
export const FEATURE_AREAS = [
  { id: 'core', features: ['inbox', 'orders', 'contacts', 'billing', 'whatsapp_onboarding', 'own_meta_app', 'media', 'interactive_messages', 'notifications', 'command_bar', 'order_exports'] },
  { id: 'stores', features: ['commerce', 'commerce_woocommerce', 'commerce_sheets', 'commerce_custom', 'store_pages'] },
  { id: 'confirmation', features: ['risk', 'risk_actions', 'deposits', 'deposit_links', 'confirmation_ladder', 'call_queue', 'order_checks', 'upsell'] },
  { id: 'delivery', features: ['couriers', 'payment_links', 'customer_pages'] },
  { id: 'growth', features: ['campaigns', 'automations', 'chat_commerce', 'crm'] },
  { id: 'channels', features: ['instagram', 'messenger', 'webchat'] },
  { id: 'ai', features: ['ai_assist', 'ai_agent'] },
  { id: 'reports', features: ['reports', 'profit', 'ad_spend'] },
  { id: 'team', features: ['supervision', 'branches', 'data_requests', 'retention', 'gulf', 'developer_api', 'outbox', 'go_dispatcher'] },
] as const

export type AreaId = (typeof FEATURE_AREAS)[number]['id'] | 'other'

export function featureArea(key: string): AreaId {
  return FEATURE_AREAS.find((a) => (a.features as readonly string[]).includes(key))?.id ?? 'other'
}

/** Rows grouped by area, in the order of the screen; empty areas are left out. */
export function groupByArea<T extends { feature: string }>(rows: readonly T[]): { id: AreaId; rows: T[] }[] {
  const order = (a: AreaId, key: string) => (FEATURE_AREAS.find((x) => x.id === a)?.features as readonly string[] | undefined)?.indexOf(key) ?? 0
  return [...FEATURE_AREAS.map((a) => a.id as AreaId), 'other' as const]
    .map((id) => ({ id, rows: rows.filter((r) => featureArea(r.feature) === id).sort((a, b) => order(id, a.feature) - order(id, b.feature)) }))
    .filter((g) => g.rows.length > 0)
}

/** "commerce_woocommerce" → "Commerce woocommerce": the name of a feature this build has no words for. */
export function featureWords(key: string): string {
  const words = key.replace(/_/g, ' ')
  return words.charAt(0).toUpperCase() + words.slice(1)
}

export function stageTone(stage: string | null | undefined): 'ok' | 'info' | 'warn' | 'mute' {
  return stage === 'live' ? 'ok' : stage === 'beta' ? 'info' : stage === 'pilot' ? 'warn' : 'mute'
}

/** The i18n key of where a feature stands (`ff.where.*`): stopped wins; `default` says what the server's setting does. */
export function whereKey(f: Pick<Feature, 'state' | 'config' | 'emergency_at'>): string {
  if (f.emergency_at) return 'stopped'
  if (f.state === 'default') return `default_${f.config ?? 'none'}`
  return f.state
}

/**
 * Why picked customers do nothing right now, or null: the feature still follows the server's setting, it is off, or it
 * is stopped for everyone (the API's resolver reads the picks after all three). The screen has to say so (`ff.picks.no.*`).
 */
export function picksIgnored(f: Pick<Feature, 'state' | 'emergency_at'>): 'stopped' | 'default' | 'off' | null {
  if (f.emergency_at) return 'stopped'
  return f.state === 'default' || f.state === 'off' ? f.state : null
}

/** Percent steps only mean something for the states that reach many workspaces. */
export function hasPercent(state: FeatureState): boolean {
  return state === 'plans' || state === 'everyone'
}

export interface FeatureFilters { q: string; state: string; area: string; stage: string; plan: string; view: string; scheduled: boolean }
export const noFilters = (): FeatureFilters => ({ q: '', state: '', area: '', stage: '', plan: '', view: '', scheduled: false })

export function filterFeatures<T extends Feature>(rows: readonly T[], f: FeatureFilters, nameOf: (key: string) => string): T[] {
  const q = f.q.trim().toLocaleLowerCase()
  return rows.filter((r) =>
    (!q || r.feature.includes(q) || nameOf(r.feature).toLocaleLowerCase().includes(q))
    && (!f.state || r.state === f.state)
    && (!f.area || featureArea(r.feature) === f.area)
    && (!f.stage || (r.stage ?? 'none') === f.stage)
    && (!f.plan || (r.state === 'plans' && (r.plans ?? []).includes(f.plan)))
    && (!f.view || r.seller_view === f.view)
    && (!f.scheduled || !!r.next_change))
}

// ---------- one feature ----------

export type StepStatus = 'done' | 'running' | 'scheduled' | 'held'
/** `state` and `plans` when the step also changes who gets the feature; `idle` when it changes nothing. */
export interface RolloutStep { id: string; percent: number; at: string; status: StepStatus; by: string | null; reason: string; state: FeatureState | null; plans: string[] | null; idle: boolean }

/**
 * The changes planned ahead that change nothing, by the API's own rule (Rule::fold): a step made ahead of its time never
 * takes a percent down (after "everyone now", the steps still waiting are such steps).
 */
export function idleChanges(changes: readonly FeatureChange[]): Set<string> {
  const idle = new Set<string>()
  let [state, plans, percent]: [string, string[], number] = ['default', [], 100]
  for (const c of changes) {
    const [toState, toPlans] = [c.state ?? state, c.plans ?? plans]
    const to = c.percent ?? percent
    if (c.scheduled && to < percent && hasPercent(state as FeatureState) && toState === state && same(toPlans, plans)) idle.add(c.id)
    else percent = to
    state = toState
    plans = toPlans
  }
  return idle
}

/**
 * The percent steps of the rollout running now, oldest first: every change with a percent since who gets it last
 * changed. The last one that happened is `running` until 100 %; cancelled ones are left out (History has them).
 */
export function rolloutSteps(changes: readonly FeatureChange[] | null | undefined): RolloutStep[] {
  const kept = [...(changes ?? [])].filter((c) => c.status !== 'cancelled').sort((a, b) => a.at.localeCompare(b.at))
  const idle = idleChanges(kept)
  let start = 0
  kept.forEach((c, i) => { if (c.status === 'done' && c.state) start = hasPercent(c.state) ? i : i + 1 })
  const steps = kept.slice(start).filter((c) => typeof c.percent === 'number' && !(idle.has(c.id) && c.status === 'done'))
  const last = steps.reduce((n, c, i) => (c.status === 'done' ? i : n), -1)
  return steps.map((c, i) => ({
    id: c.id, percent: c.percent!, at: c.at, by: c.created_by ?? null, reason: c.reason, state: c.state ?? null, plans: c.plans ?? null, idle: idle.has(c.id),
    status: c.status === 'done' ? (i === last && c.percent! < 100 ? 'running' : 'done') : (c.status as 'scheduled' | 'held'),
  }))
}

/** The percent a roll back goes to: the last lower step that happened, or null when there is nothing below. */
export function rollbackTarget(steps: readonly RolloutStep[], percent: number): number | null {
  const lower = steps.filter((s) => (s.status === 'done' || s.status === 'running') && s.percent < percent)
  return lower.at(-1)?.percent ?? null
}

export type Timing = 'now' | 'date' | 'steps'
export interface StepRow { percent: string; at: string }
export interface FeatureForm {
  state: FeatureState
  plans: string[]
  timing: Timing
  at: string
  steps: StepRow[]
  stage: string
  seller_view: SellerView
  expected_at: string
}

export function featureForm(f: Feature, toInput: (iso: string | null | undefined) => string): FeatureForm {
  return { state: f.state, plans: [...(f.plans ?? [])], timing: 'now', at: '', steps: [{ percent: '5', at: '' }, { percent: '100', at: '' }], stage: f.stage ?? '', seller_view: f.seller_view, expected_at: toInput(f.expected_at) }
}

/**
 * The form over a newer answer of the API: what the staff member changed stays, everything else follows the answer, so a
 * change someone else made meanwhile is never put back. `base` is what the form was before it was touched.
 */
export function rebaseForm(base: FeatureForm, next: FeatureForm, form: FeatureForm): FeatureForm {
  const text = JSON.stringify
  return Object.fromEntries((Object.keys(form) as (keyof FeatureForm)[]).map((k) => [k, text(form[k]) === text(base[k]) ? next[k] : form[k]])) as unknown as FeatureForm
}

/** What a change is decided on: when it differs, someone changed the feature since this page read it. */
export function ruleMark(f: Feature): string {
  return JSON.stringify([f.state, [...(f.plans ?? [])].sort(), f.percent, f.stage, f.seller_view, f.expected_at, f.paused_at, f.emergency_at,
    (f.changes ?? []).filter((c) => c.status === 'scheduled' || c.status === 'held').map((c) => [c.id, c.at]).sort()])
}

const same = (a: readonly string[], b: readonly string[]) => a.length === b.length && [...a].sort().join() === [...b].sort().join()

export type FormProblem = 'plans' | 'at' | 'atPast' | 'steps' | 'stepsOrder' | 'expected'
/** What the form asks for, field by field, for the "N changes" list. */
export type FormChange = 'state' | 'plans' | 'steps' | 'stage' | 'seller_view' | 'expected_at'

/**
 * The PATCH body with only what differs from the feature, or what is wrong. A new rule (state, plans or steps) carries
 * its timing; labels apply at once. `toIso` reads a Cairo `datetime-local` value.
 */
export function featureChange(f: Feature, form: FeatureForm, toIso: (v: string) => string | null, now: number = Date.now()): { changes: FormChange[]; body: FeatureChangeInput; problems: FormProblem[] } {
  const body: FeatureChangeInput = {}
  const changes: FormChange[] = []
  const problems: FormProblem[] = []
  const state = form.state !== f.state
  const plans = form.state === 'plans' && (state || !same(form.plans, f.plans ?? []))
  const steps = form.timing === 'steps' && hasPercent(form.state)
  if (state) { body.state = form.state; changes.push('state') }
  if (plans) {
    body.plans = [...form.plans]
    if (!state) changes.push('plans')
    if (!form.plans.length) problems.push('plans')
  }
  if (steps) {
    changes.push('steps')
    const read = form.steps.map((s) => ({ percent: Number(toWesternDigits(s.percent).trim() || Number.NaN), at: s.at ? toIso(s.at) : null, typed: s.at }))
    if (!read.length || read.some((s) => !/^\d+$/.test(String(s.percent)) || s.percent < 1 || s.percent > 100 || (s.typed && !s.at)) || read.some((s, i) => i > 0 && !s.at)) problems.push('steps')
    else if (read.some((s, i) => i > 0 && (s.percent <= read[i - 1]!.percent || s.at! <= (read[i - 1]!.at ?? new Date(now).toISOString())))) problems.push('stepsOrder')
    else if (read[0]!.at && Date.parse(read[0]!.at) < now) problems.push('atPast')
    body.steps = read.map((s) => ({ percent: s.percent, at: s.at }))
  } else if (state || plans) {
    if (hasPercent(form.state) && state) body.percent = 100
    if (form.timing === 'date') {
      const at = toIso(form.at)
      if (!at) problems.push('at')
      else if (Date.parse(at) < now) problems.push('atPast')
      else body.at = at
    }
  }
  if (form.stage !== (f.stage ?? '')) { body.stage = (form.stage || null) as FeatureChangeInput['stage']; changes.push('stage') }
  if (form.seller_view !== f.seller_view) { body.seller_view = form.seller_view; changes.push('seller_view') }
  const expected = form.expected_at ? toIso(form.expected_at) : null
  if (form.expected_at && !expected) problems.push('expected')
  if ((expected ? Date.parse(expected) : 0) !== (f.expected_at ? Math.floor(Date.parse(f.expected_at) / 60_000) * 60_000 : 0)) { body.expected_at = expected; changes.push('expected_at') }
  return { changes, body, problems }
}

/** Taking a plan out here is refused by the API while its workspaces have the feature: the plan matrix asks what they keep. */
export function plansRemoved(f: Feature, form: FeatureForm): string[] {
  return f.state === 'plans' && form.state === 'plans' ? (f.plans ?? []).filter((p) => !form.plans.includes(p)) : []
}

/** What a preview does to the feature itself and to the others it touches. */
export function effectLines(effect: FeatureEffect | null | undefined): { feature: string; on: number; off: number }[] {
  return Object.entries(effect?.changes ?? {}).map(([feature, c]) => ({ feature, on: c?.turns_on ?? 0, off: c?.turns_off ?? 0 })).filter((l) => l.on || l.off)
}

/** Two previews that say the same: the same workspaces gained and lost, and the same needs in the way. */
export function sameEffect(a: FeatureEffect, b: FeatureEffect): boolean {
  const text = (e: FeatureEffect) => JSON.stringify([effectLines(e).sort((x, y) => x.feature.localeCompare(y.feature)), (e.needs ?? []).map((n) => [n.feature, n.workspaces]).sort(), e.kept ?? 0])
  return text(a) === text(b)
}

/** The rules a workspace count is listed under, in the order they win; `on` says whether the rule gives the feature. */
export const RULES = ['emergency', 'override', 'lab', 'everyone', 'plan', 'picked', 'default', 'rollout_waiting', 'not_in_plan', 'not_picked', 'needs', 'off'] as const
export function ruleRows(byRule: Record<string, number> | null | undefined): { rule: string; n: number }[] {
  const rank = (r: string) => { const i = (RULES as readonly string[]).indexOf(r); return i < 0 ? RULES.length : i }
  return Object.entries(byRule ?? {}).filter(([, n]) => n > 0).map(([rule, n]) => ({ rule, n })).sort((a, b) => rank(a.rule) - rank(b.rule))
}

/** Refusals of the feature API said in our own words (`ff.errors.*`), or null: the server's detail is shown. */
const FEATURE_ERRORS = ['feature-needs', 'choice-required', 'steps-out-of-order', 'date-in-past', 'feature-paused', 'feature-not-paused', 'nothing-to-roll-back', 'feature-stopped', 'feature-not-stopped', 'change-applied', 'unknown-change', 'not-picked', 'releases-paused', 'releases-not-paused', 'step-up-required', 'feature-not-by-plan', 'unknown-plan']
/** The feature as it is now, when someone changed it since it was read here (409 `feature-changed`); else null. */
export function featureNow(p: { code: string; current?: unknown }): Feature | null {
  const current = p.code === 'feature-changed' ? (p.current as Feature | undefined) : undefined
  return current && typeof current.feature === 'string' ? current : null
}

export function featureErrorKey(p: { code: string }): string | null {
  return FEATURE_ERRORS.includes(p.code) ? `ff.errors.${p.code}` : null
}

// ---------- the release calendar ----------

/** Six weeks from the Saturday on or before `day` (the Egyptian week), as rows of seven days. */
export function calendarWeeks(day: string, weeks = 6): string[][] {
  const weekday = new Date(`${day}T12:00:00Z`).getUTCDay() // 0 Sunday … 6 Saturday
  const start = addDays(day, -((weekday + 1) % 7))
  return Array.from({ length: weeks }, (_, w) => Array.from({ length: 7 }, (_, d) => addDays(start, w * 7 + d)))
}

/** Things with a moment, by their Cairo day. */
export function byCairoDay<T extends { at?: string | null }>(rows: readonly T[]): Map<string, T[]> {
  const out = new Map<string, T[]>()
  for (const r of rows) {
    if (!r.at) continue
    const day = cairoDay(r.at)
    out.set(day, [...(out.get(day) ?? []), r])
  }
  return out
}

// ---------- the plan matrix ----------

export interface MatrixTick { feature: string; plan: string; included: boolean }

/** The ticks that differ from what is saved. */
export function matrixChanges(saved: readonly { feature?: string; plans?: string[] }[], ticks: Record<string, string[]>): MatrixTick[] {
  return saved.flatMap((row) => {
    const before = row.plans ?? []
    const after = ticks[row.feature ?? ''] ?? before
    return [
      ...after.filter((p) => !before.includes(p)).map((plan) => ({ feature: row.feature!, plan, included: true })),
      ...before.filter((p) => !after.includes(p)).map((plan) => ({ feature: row.feature!, plan, included: false })),
    ]
  })
}
