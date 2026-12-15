/**
 * Settings › WhatsApp, the logic behind "Connect WhatsApp" (#48), the numbers list (#267) and number health (#54),
 * kept out of the components so it can be tested.
 *
 * Connecting: POST /whatsapp/onboarding answers a one-time `state` and how to launch the provider's signup. The
 * state is kept in this browser until the provider sends the person back; what comes back is only believed when it
 * carries the same state (a link someone else made must never finish a signup here).
 */
import type { components } from '~/types/api'

export type WaNumber = components['schemas']['WhatsAppNumber']
export type NumberHealth = components['schemas']['NumberHealth']
export type NumberAlert = components['schemas']['NumberAlert']
export type NumberLimit = components['schemas']['NumberLimitUsage']
type Tone = 'success' | 'warning' | 'danger' | 'neutral'

// ---------- the signup kept while the person is at the provider ----------

export interface PendingOnboarding {
  id: string
  state: string
  provider: string
  /** ISO time the API gave; the signup is useless after it. */
  expiresAt: string | null
}

type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null

const PENDING_KEY = (workspaceId: string) => `trik.wa.onboarding.${workspaceId}`

export function savePending(store: Store, workspaceId: string, pending: PendingOnboarding): void {
  try {
    store?.setItem(PENDING_KEY(workspaceId), JSON.stringify(pending))
  } catch {
    // private mode or a full store: the redirect flow then ends in "start again", never in a wrong connection
  }
}

export function readPending(store: Store, workspaceId: string): PendingOnboarding | null {
  try {
    const v: unknown = JSON.parse(store?.getItem(PENDING_KEY(workspaceId)) ?? 'null')
    if (!v || typeof v !== 'object') return null
    const p = v as Record<string, unknown>
    if (typeof p.id !== 'string' || typeof p.state !== 'string' || !p.id || !p.state) return null
    return { id: p.id, state: p.state, provider: typeof p.provider === 'string' ? p.provider : '', expiresAt: typeof p.expiresAt === 'string' ? p.expiresAt : null }
  } catch {
    return null
  }
}

export function clearPending(store: Store, workspaceId: string): void {
  try {
    store?.removeItem(PENDING_KEY(workspaceId))
  } catch {
    // nothing to clear
  }
}

// ---------- the return from the provider (/settings/whatsapp?state=…&client=…&channels=[…]) ----------

/** The query parameters a provider return carries: taken off the address once read. */
export const RETURN_PARAMS = ['state', 'client', 'channels', 'error', 'error_description'] as const

/** What the complete endpoint takes for a 360dialog return. */
export interface CompleteBody { state: string; client_id?: string; channel_id?: string; error?: 'cancelled' }

export type OnboardingReturn =
  | { kind: 'none' }
  | { kind: 'complete'; id: string; body: CompleteBody }
  /** The provider sent the person back without a number: the signup is closed as cancelled. */
  | { kind: 'cancelled'; id: string; body: CompleteBody }
  /** No state in the address, or no signup was started in this browser: nothing is sent. */
  | { kind: 'missing' }
  /** The state is not the one this browser started with: nothing is sent. */
  | { kind: 'forged' }
  | { kind: 'expired' }

const ID = /^[A-Za-z0-9_-]{1,64}$/
const one = (v: unknown): string => (typeof v === 'string' ? v : Array.isArray(v) && typeof v[0] === 'string' ? v[0] : '')

/** 360dialog sends the channels as `[id]` or `[id1,id2]`: the first one is the number just connected. */
export function firstChannel(raw: string): string {
  return raw.replace(/^\[|\]$/g, '').split(',')[0]?.trim() ?? ''
}

/**
 * Reads the address the provider sent the person back to. Only a return with the state this browser kept goes on
 * to the API; everything else is explained on the page without a request.
 */
export function readOnboardingReturn(query: Record<string, unknown>, pending: PendingOnboarding | null, now: number = Date.now()): OnboardingReturn {
  const state = one(query.state)
  const client = one(query.client)
  const channels = one(query.channels)
  const error = one(query.error)
  if (!state && !client && !channels && !error) return { kind: 'none' }
  if (!state || !pending) return { kind: 'missing' }
  if (state !== pending.state) return { kind: 'forged' }
  if (pending.expiresAt && Date.parse(pending.expiresAt) <= now) return { kind: 'expired' }
  const channel = firstChannel(channels)
  if (error || !client || !channel) return { kind: 'cancelled', id: pending.id, body: { state, error: 'cancelled' } }
  if (!ID.test(client) || !ID.test(channel)) return { kind: 'missing' }
  return { kind: 'complete', id: pending.id, body: { state, client_id: client, channel_id: channel } }
}

// ---------- failures: one explanation and one next step each ----------

/** What the person does next: start a new signup, try the same one again, upgrade, or ask Trik. */
export type FailureAction = 'restart' | 'retry' | 'billing' | 'support'

export const ONBOARDING_FAILURES: Record<string, FailureAction> = {
  'onboarding-cancelled': 'restart',
  'onboarding-rejected': 'restart',
  'number-registered-elsewhere': 'restart',
  'number-connected-elsewhere': 'restart',
  'number-already-connected': 'restart',
  'onboarding-token-invalid': 'restart',
  'onboarding-expired': 'restart',
  'onboarding-state-invalid': 'restart',
  'onboarding-closed': 'restart',
  'plan-number-limit': 'billing',
  'number-limit': 'support',
  'onboarding-provider-unavailable': 'retry',
  'onboarding-unavailable': 'support',
  'email-not-verified': 'support',
  // found in the browser, before any request
  'state-missing': 'restart',
  'state-forged': 'restart',
  'popup-blocked': 'restart',
  'sdk-blocked': 'restart',
  network: 'retry',
  server: 'retry',
  unknown: 'restart',
}

export interface OnboardingFailure {
  /** A key of `whatsapp.onboard.failures`. */
  code: string
  action: FailureAction
  /** `plan-number-limit`: what the plan allows. */
  limit?: number
  plan?: string
  /** Seconds the API asked to wait before the retry. */
  retryAfter?: number
}

/** The failure to show for a problem the API answered (or a network error). */
export function onboardingFailure(problem: { status: number; code: string; retryAfter?: number; extra?: Record<string, unknown> }): OnboardingFailure {
  const extra = problem.extra ?? {}
  // a signup that already ended says how: show that reason, not "closed"
  const closedWith = problem.code === 'onboarding-closed' && typeof extra.failure_code === 'string' && extra.failure_code in ONBOARDING_FAILURES ? extra.failure_code : null
  const code = closedWith ?? (problem.code in ONBOARDING_FAILURES ? problem.code : problem.status === 0 ? 'network' : problem.status >= 500 || problem.status === 429 ? 'server' : 'unknown')
  return {
    code,
    action: ONBOARDING_FAILURES[code] ?? 'restart',
    limit: typeof extra.limit === 'number' ? extra.limit : undefined,
    plan: typeof extra.plan === 'string' ? extra.plan : undefined,
    retryAfter: problem.retryAfter,
  }
}

export const localFailure = (code: 'state-missing' | 'state-forged' | 'onboarding-expired' | 'popup-blocked' | 'sdk-blocked' | 'onboarding-cancelled'): OnboardingFailure => ({ code, action: ONBOARDING_FAILURES[code] ?? 'restart' })

// ---------- Meta Embedded Signup (only when the API says provider = meta) ----------

export interface MetaSignupResult { code: string; waba_id: string; phone_number_id: string }

/**
 * Meta's signup window reports the chosen number with a `message` event from facebook.com:
 * `{ type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH' | 'CANCEL' | 'ERROR', data: { phone_number_id, waba_id } }`.
 * Anything from another origin is ignored.
 */
export function parseMetaMessage(origin: string, data: unknown): { event: 'finish'; waba_id: string; phone_number_id: string } | { event: 'cancel' } | null {
  if (!/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/.test(origin)) return null
  let msg: unknown = data
  if (typeof data === 'string') {
    try {
      msg = JSON.parse(data)
    } catch {
      return null
    }
  }
  if (!msg || typeof msg !== 'object' || (msg as { type?: unknown }).type !== 'WA_EMBEDDED_SIGNUP') return null
  const { event, data: d } = msg as { event?: unknown; data?: Record<string, unknown> }
  const name = typeof event === 'string' ? event.toUpperCase() : ''
  if (name === 'CANCEL' || name === 'ERROR') return { event: 'cancel' }
  if (!name.startsWith('FINISH')) return null
  const waba = d?.waba_id
  const phone = d?.phone_number_id
  if (typeof waba !== 'string' || typeof phone !== 'string' || !/^\d{5,32}$/.test(waba) || !/^\d{5,32}$/.test(phone)) return null
  return { event: 'finish', waba_id: waba, phone_number_id: phone }
}

/** The part of Meta's SDK this needs. */
export interface FacebookSdk {
  init(options: Record<string, unknown>): void
  login(callback: (response: { authResponse?: { code?: string } | null }) => void, options: Record<string, unknown>): void
}

export interface MetaSignupDeps {
  /** Loads Meta's SDK (the app loads it from connect.facebook.net; tests pass a fake). */
  loadSdk: () => Promise<FacebookSdk>
  /** Listens to window messages; returns how to stop. */
  listen: (handler: (origin: string, data: unknown) => void) => () => void
}

/**
 * Runs Meta's Embedded Signup with the config the API gave (`app_id`, `config_id`, `graph_version`, `extras`).
 * Resolves with the code and the ids to complete with, or `null` when the person closed the window.
 * Rejects when the SDK can't be loaded.
 */
export async function runMetaSignup(config: Record<string, unknown>, deps: MetaSignupDeps): Promise<MetaSignupResult | null> {
  const sdk = await deps.loadSdk()
  sdk.init({ appId: String(config.app_id ?? ''), version: String(config.graph_version ?? 'v24.0'), autoLogAppEvents: false, xfbml: false })
  let ids: { waba_id: string; phone_number_id: string } | null = null
  let cancelled = false
  const stop = deps.listen((origin, data) => {
    const m = parseMetaMessage(origin, data)
    if (m?.event === 'finish') ids = { waba_id: m.waba_id, phone_number_id: m.phone_number_id }
    else if (m?.event === 'cancel') cancelled = true
  })
  try {
    const code = await new Promise<string | null>((resolve) => {
      sdk.login((response) => resolve(response.authResponse?.code ?? null), {
        config_id: String(config.config_id ?? ''),
        response_type: 'code',
        override_default_response_type: true,
        extras: config.extras ?? { sessionInfoVersion: '3', setup: {} },
      })
    })
    const got = ids as { waba_id: string; phone_number_id: string } | null
    if (!code || cancelled || !got) return null
    return { code, ...got }
  } finally {
    stop()
  }
}

// ---------- numbers (#267) ----------

/**
 * The colours a number can have in the inbox, as the API stores them (#RRGGBB). Each is 4.5:1 or more on white.
 * No lime: lime only means "confirmed".
 */
export const NUMBER_COLORS = [
  { id: 'indigo', hex: '#4F3BF0' },
  { id: 'blue', hex: '#1D6FD8' },
  { id: 'teal', hex: '#0F7B74' },
  { id: 'green', hex: '#1E7A46' },
  { id: 'amber', hex: '#B45309' },
  { id: 'orange', hex: '#C2410C' },
  { id: 'red', hex: '#C81E1E' },
  { id: 'pink', hex: '#BE2A78' },
  { id: 'purple', hex: '#7C3AED' },
  { id: 'gray', hex: '#5B6170' },
] as const

export const DEFAULT_NUMBER_COLOR = '#5B6170'

/** A safe colour for an inline style: the stored one when it is a hex colour, else grey. */
export function numberColor(color: string | null | undefined): string {
  return typeof color === 'string' && /^#[0-9a-fA-F]{6}$/.test(color) ? color : DEFAULT_NUMBER_COLOR
}

/** The phone as customers see it (the provider's display number), else the provider id. */
export function numberPhone(n: Pick<WaNumber, 'display_phone_number' | 'external_id'>): string {
  return n.display_phone_number || n.external_id || '—'
}

/** What the team calls the number: its label, else the phone. */
export function numberName(n: Pick<WaNumber, 'label' | 'display_phone_number' | 'external_id'>): string {
  return n.label?.trim() || numberPhone(n)
}

/** Connected numbers first (real ones before the test number), then the disconnected ones. */
export function sortNumbers<T extends Pick<WaNumber, 'status' | 'test'>>(numbers: readonly T[]): T[] {
  const rank = (n: T) => (n.status === 'active' ? 0 : 2) + (n.test ? 1 : 0)
  return [...numbers].sort((a, b) => rank(a) - rank(b))
}

/** Can another number be connected, by the plan (or Trik's ceiling)? Unknown limit: yes, the API decides. */
export function limitReached(limit: NumberLimit | null | undefined): boolean {
  return typeof limit?.limit === 'number' && typeof limit.used === 'number' && limit.used >= limit.limit
}

// ---------- health (#54) ----------

/** Green, yellow and red as WhatsApp reports them: success, warning and danger tokens (never lime). */
export function qualityTone(rating: string | null | undefined): Tone {
  const r = (rating ?? '').toUpperCase()
  return r === 'GREEN' ? 'success' : r === 'YELLOW' ? 'warning' : r === 'RED' ? 'danger' : 'neutral'
}
export const qualityKey = (rating: string | null | undefined): 'green' | 'yellow' | 'red' | 'unknown' => {
  const r = (rating ?? '').toUpperCase()
  return r === 'GREEN' ? 'green' : r === 'YELLOW' ? 'yellow' : r === 'RED' ? 'red' : 'unknown'
}

export const TIER_LIMITS: Record<string, number | null> = { TIER_50: 50, TIER_250: 250, TIER_1K: 1000, TIER_2K: 2000, TIER_10K: 10_000, TIER_100K: 100_000, TIER_UNLIMITED: null }

/** The customers a number may start conversations with in 24 hours; `null`: no limit; `undefined`: not known yet. */
export function tierLimit(tier: string | null | undefined): number | null | undefined {
  const t = (tier ?? '').toUpperCase()
  return t in TIER_LIMITS ? TIER_LIMITS[t] : undefined
}

export interface TierUsage { used: number; limit: number | null | undefined; share: number | null; level: 'ok' | 'near' | 'full' | 'none' }

/** Today's use against the tier. `near` from 80% (where the API alerts), `full` at the limit. */
export function tierUsage(health: Pick<NumberHealth, 'tier_usage' | 'messaging_tier'> | null | undefined): TierUsage {
  const u = health?.tier_usage
  const limit = typeof u?.limit === 'number' ? u.limit : tierLimit(u?.tier ?? health?.messaging_tier)
  const used = Math.max(0, u?.used ?? 0)
  if (typeof limit !== 'number' || limit <= 0) return { used, limit, share: null, level: 'none' }
  const share = typeof u?.share === 'number' ? u.share : used / limit
  return { used, limit, share, level: share >= 1 ? 'full' : share >= 0.8 ? 'near' : 'ok' }
}

const known = <K extends string>(value: string | null | undefined, keys: readonly K[], other: K): K => {
  const v = (value ?? '').toLowerCase()
  return (keys as readonly string[]).includes(v) ? (v as K) : other
}

export const ACCOUNT_STATES = ['connected', 'flagged', 'restricted', 'disabled', 'banned', 'pending'] as const
export const accountKey = (status: string | null | undefined) => known(status, ACCOUNT_STATES, 'unknown' as never) as (typeof ACCOUNT_STATES)[number] | 'unknown'
export function accountTone(status: string | null | undefined): Tone {
  const k = accountKey(status)
  return k === 'connected' ? 'success' : k === 'flagged' || k === 'pending' ? 'warning' : k === 'unknown' ? 'neutral' : 'danger'
}

export const NAME_STATES = ['approved', 'pending_review', 'declined', 'available_without_review', 'expired', 'none'] as const
export const nameKey = (status: string | null | undefined) => known(status, NAME_STATES, 'unknown' as never) as (typeof NAME_STATES)[number] | 'unknown'
export function nameTone(status: string | null | undefined): Tone {
  const k = nameKey(status)
  return k === 'approved' || k === 'available_without_review' ? 'success' : k === 'pending_review' ? 'warning' : k === 'declined' || k === 'expired' ? 'danger' : 'neutral'
}

/** The worst thing on the card: what the number's header says at a glance. */
export function healthLevel(health: NumberHealth | components['schemas']['NumberHealthSummary'] | null | undefined, usage?: TierUsage): 'ok' | 'warning' | 'danger' | 'unknown' {
  if (!health) return 'unknown'
  const tones = [qualityTone(health.quality_rating), accountTone(health.account_status), nameTone(health.name_status)]
  if (tones.includes('danger') || (health.policy_flags ?? []).length) return 'danger'
  if (tones.includes('warning') || usage?.level === 'near' || usage?.level === 'full') return 'warning'
  return tones.every((t) => t === 'neutral') ? 'unknown' : 'ok'
}

export const ALERT_KINDS = ['tier_limit_near', 'quality_dropped', 'number_flagged', 'number_restricted', 'name_declined'] as const
export const alertTone = (kind: string): 'warning' | 'danger' => (kind === 'number_restricted' || kind === 'name_declined' ? 'danger' : 'warning')

// Dismissed alerts are remembered in this browser (the API has no "dismiss" yet): a new alert always shows.
const DISMISSED_KEY = (workspaceId: string) => `trik.wa.alerts.dismissed.${workspaceId}`

export function readDismissed(store: Store, workspaceId: string): string[] {
  try {
    const v: unknown = JSON.parse(store?.getItem(DISMISSED_KEY(workspaceId)) ?? '[]')
    return Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string') : []
  } catch {
    return []
  }
}

/** Adds an alert to the dismissed list (the newest 200 are kept). */
export function dismissAlert(store: Store, workspaceId: string, id: string): string[] {
  const next = [...readDismissed(store, workspaceId).filter((x) => x !== id), id].slice(-200)
  try {
    store?.setItem(DISMISSED_KEY(workspaceId), JSON.stringify(next))
  } catch {
    // hidden for this visit only
  }
  return next
}

export const visibleAlerts = (alerts: readonly NumberAlert[] | null | undefined, dismissed: readonly string[]): NumberAlert[] => (alerts ?? []).filter((a) => !dismissed.includes(a.id))
