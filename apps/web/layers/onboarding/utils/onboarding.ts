/**
 * Pure logic of the onboarding screens (W50 to W53), tested in tests/unit/onboarding.spec.ts.
 *
 * Onboarding is the setup checklist as a full-page flow: connect WhatsApp, connect a store, then the steps that are
 * done in Settings. Every state comes from an API read (useOnboarding); nothing here invents a value.
 */
import type { StepState } from '../../../app/utils/setup'
import { ONBOARDING_FAILURES, type FailureAction } from '../../settings/utils/whatsappSetup'
import { CONNECTOR_FEATURE, type Platform } from '../../settings/utils/stores'

// ---------- the steps ----------

export type OnboardingStepId = 'whatsapp' | 'store' | 'payments' | 'couriers' | 'rules' | 'team'

/** In the order the drawing lists them. `whatsapp` and `store` are done inside onboarding; the rest in Settings. */
export const ONBOARDING_STEPS: readonly { id: OnboardingStepId; to: string; inside: boolean }[] = [
  { id: 'whatsapp', to: '/onboarding/whatsapp', inside: true },
  { id: 'store', to: '/onboarding/store', inside: true },
  { id: 'payments', to: '/settings/payments', inside: false },
  { id: 'couriers', to: '/settings/shipping', inside: false },
  { id: 'rules', to: '/confirmations/settings', inside: false },
  { id: 'team', to: '/settings/team', inside: false },
]

export interface OnboardingStep {
  id: OnboardingStepId
  /** Its number among the steps this workspace has (1-based). */
  n: number
  state: StepState
  to: string
  inside: boolean
}

/**
 * The steps this workspace has, numbered. A step whose feature is not rolled out here (`soon`: the API answers 404)
 * is left out, like every other entry of a flagged feature; WhatsApp is always a step.
 */
export function onboardingSteps(states: Partial<Record<OnboardingStepId, StepState>>): OnboardingStep[] {
  return ONBOARDING_STEPS
    .filter((s) => s.id === 'whatsapp' || states[s.id] !== 'soon')
    .map((s, i) => ({ ...s, n: i + 1, state: states[s.id] ?? 'unknown' }))
}

export function onboardingProgress(steps: readonly OnboardingStep[]): { done: number; total: number } {
  return { done: steps.filter((s) => s.state === 'done').length, total: steps.length }
}

/** Every step is done. Never true while a state is still unknown (loading, or a read that failed). */
export function onboardingComplete(steps: readonly OnboardingStep[]): boolean {
  return steps.length > 0 && steps.every((s) => s.state === 'done')
}

/** The reads have not answered yet (or all failed): nothing to decide on. */
export function onboardingUnknown(steps: readonly OnboardingStep[]): boolean {
  return steps.every((s) => s.state === 'unknown')
}

/**
 * The step /onboarding opens: the first one this person can do now, else the first that is not done (someone else
 * must do it, or it waits), else null when all are done.
 */
export function currentOnboardingStep(steps: readonly OnboardingStep[]): OnboardingStep | null {
  return steps.find((s) => s.state === 'todo') ?? steps.find((s) => s.state !== 'done') ?? null
}

/** The step "Continue" leads to after `id`: the next one that is not done, in order; null when none is left. */
export function nextOnboardingStep(steps: readonly OnboardingStep[], id: OnboardingStepId): OnboardingStep | null {
  const at = steps.findIndex((s) => s.id === id)
  return steps.slice(at + 1).find((s) => s.state !== 'done') ?? steps.slice(0, Math.max(at, 0)).find((s) => s.state !== 'done') ?? null
}

/** How a step shows in the list: its mark, and whether it is a link (a step nobody here can do yet is named, not linked). */
export function onboardingStepView(step: OnboardingStep, current: OnboardingStepId | null, routeExists: (path: string) => boolean = () => true): { mark: 'done' | 'current' | 'number'; link: boolean; note: StepState | null } {
  const mark = step.state === 'done' ? 'done' : step.id === current ? 'current' : 'number'
  // inside steps explain themselves on their page; an outside step is a dead end without access or without its page
  const link = step.inside || ((step.state === 'todo' || step.state === 'done' || step.state === 'pending') && routeExists(step.to))
  const note = step.state === 'noAccess' || step.state === 'needsEmail' || step.state === 'pending' ? step.state : null
  return { mark, link, note }
}

// ---------- connect a store ----------

export interface StoreOption {
  platform: Platform
  /** Two letters in a tile (brand names stay in Latin letters). */
  mono: string
  /** How it connects here: a form in the page, a redirect, or in Settings (needs more than one field). */
  mode: 'shop' | 'redirect' | 'url' | 'settings'
}

const STORE_OPTIONS: readonly StoreOption[] = [
  { platform: 'shopify', mono: 'SH', mode: 'shop' },
  { platform: 'woocommerce', mono: 'WC', mode: 'url' },
  { platform: 'easyorders', mono: 'EO', mode: 'redirect' },
  { platform: 'sheets', mono: 'GS', mode: 'redirect' },
  { platform: 'custom', mono: 'API', mode: 'settings' },
]

/** The store platforms this workspace may connect (each newer connector sits behind its own feature). */
export function storeOptions(optIn: (feature: string) => boolean): StoreOption[] {
  return STORE_OPTIONS.filter((o) => !CONNECTOR_FEATURE[o.platform] || optIn(CONNECTOR_FEATURE[o.platform]!))
}

/**
 * What was typed as a Shopify address, as the handle before `.myshopify.com`: "laila-fashion",
 * "laila-fashion.myshopify.com", "https://laila-fashion.myshopify.com/admin" and
 * "https://admin.shopify.com/store/laila-fashion" all give "laila-fashion". Null when it is not one (a custom
 * domain, an empty field): the API refuses those too.
 */
export function shopifyHandle(input: string): string | null {
  let s = input.trim().toLowerCase()
  if (!s) return null
  s = s.replace(/^https?:\/\//, '')
  const admin = s.match(/^admin\.shopify\.com\/store\/([^/?#]+)/)
  if (admin) s = admin[1]!
  s = s.replace(/[/?#].*$/, '').replace(/\.myshopify\.com$/, '')
  return /^[a-z0-9][a-z0-9-]{0,59}$/.test(s) ? s : null
}

/** The stores that count as connected, the one heard from most recently first. */
export function connectedStores<T extends { status?: string; installed_at?: string | null }>(stores: readonly T[]): T[] {
  return stores.filter((s) => s.status === 'active').sort((a, b) => (b.installed_at ?? '').localeCompare(a.installed_at ?? ''))
}

// ---------- the first confirmed order ----------

/** Seconds from the order being placed to its confirmation; null when either time is missing or they are out of order. */
export function confirmSeconds(order: { placed_at?: string | null; confirmed_at?: string | null }): number | null {
  const from = Date.parse(order.placed_at ?? '')
  const to = Date.parse(order.confirmed_at ?? '')
  if (Number.isNaN(from) || Number.isNaN(to) || to < from) return null
  return Math.round((to - from) / 1000)
}

/** A duration for a sentence: seconds under a minute, minutes under an hour, then hours (i18n keys under onboarding.firstOrder.took). */
export function tookParts(seconds: number): { unit: 'seconds' | 'minutes' | 'hours'; n: number } {
  if (seconds < 60) return { unit: 'seconds', n: Math.max(1, seconds) }
  if (seconds < 3600) return { unit: 'minutes', n: Math.round(seconds / 60) }
  return { unit: 'hours', n: Math.round(seconds / 3600) }
}

export interface FirstOrderMoment { id: 'arrived' | 'sent' | 'confirmed'; at: string; by?: 'customer' | 'team' }

/**
 * What happened to the confirmed order, from the order and its confirmation run: it arrived, the confirmation went
 * out on WhatsApp (only when a message was really sent), and it was confirmed (by the customer when the run says
 * so, else by the team). Moments without a time are left out.
 */
export function firstOrderMoments(
  order: { placed_at?: string | null; confirmed_at?: string | null },
  run: { created_at?: string | null; messages_sent?: number; outcome?: string | null } | null | undefined,
): FirstOrderMoment[] {
  const out: FirstOrderMoment[] = []
  if (order.placed_at) out.push({ id: 'arrived', at: order.placed_at })
  if (run?.created_at && (run.messages_sent ?? 0) > 0) out.push({ id: 'sent', at: run.created_at })
  if (order.confirmed_at) out.push({ id: 'confirmed', at: order.confirmed_at, by: run?.outcome === 'confirmed' ? 'customer' : 'team' })
  return out
}

// ---------- connecting WhatsApp: every way it can stop (W53) ----------

export type ProblemGroup = 'window' | 'number' | 'back' | 'ours'

/** Every failure the connect flow can show, grouped as the drawing lists them. */
export const PROBLEM_GROUPS: Record<ProblemGroup, readonly string[]> = {
  window: ['onboarding-cancelled', 'popup-blocked', 'sdk-blocked', 'onboarding-token-invalid', 'onboarding-rejected'],
  number: ['number-registered-elsewhere', 'number-connected-elsewhere', 'number-already-connected', 'plan-number-limit', 'number-limit'],
  back: ['onboarding-expired', 'onboarding-state-invalid', 'state-missing', 'onboarding-closed'],
  ours: ['email-not-verified', 'onboarding-provider-unavailable', 'onboarding-unavailable', 'network', 'server', 'unknown'],
}
export const PROBLEM_GROUP_ORDER: readonly ProblemGroup[] = ['window', 'number', 'back', 'ours']
export const PROBLEM_COUNT = PROBLEM_GROUP_ORDER.reduce((n, g) => n + PROBLEM_GROUPS[g].length, 0)

/** The row of the list a failure code is explained by (a forged link reads the same as a state the API refused). */
export function problemRow(code: string | null | undefined): string | null {
  if (!code) return null
  const row = code === 'state-forged' ? 'onboarding-state-invalid' : code
  return PROBLEM_GROUP_ORDER.some((g) => PROBLEM_GROUPS[g].includes(row)) ? row : code in ONBOARDING_FAILURES ? 'unknown' : null
}

export function problemGroup(code: string | null | undefined): ProblemGroup | null {
  const row = problemRow(code)
  return PROBLEM_GROUP_ORDER.find((g) => row !== null && PROBLEM_GROUPS[g].includes(row)) ?? null
}

/** The one button a failure gets: the flow's action, except an unconfirmed email, which is fixed in the account. */
export type ProblemAction = FailureAction | 'account'
export function problemAction(code: string): ProblemAction {
  return code === 'email-not-verified' ? 'account' : ONBOARDING_FAILURES[code] ?? 'restart'
}

export type ConnectStage = 'intro' | 'starting' | 'provider' | 'demo' | 'completing' | 'failed' | 'connected'
export type MiniStepState = 'done' | 'current' | 'failed' | 'todo'

/** Failures found before the provider's window ever opened: the flow stopped on "What you need". */
const BEFORE_SIGNUP = ['email-not-verified', 'plan-number-limit', 'number-limit', 'onboarding-unavailable']

/** The three small steps of connecting a number (what you need, sign in, check messages) for a stage of the flow. */
export function miniSteps(stage: ConnectStage, failure: string | null = null, verified = false): [MiniStepState, MiniStepState, MiniStepState] {
  if (stage === 'intro' || stage === 'starting') return ['current', 'todo', 'todo']
  if (stage === 'failed') return failure && BEFORE_SIGNUP.includes(failure) ? ['failed', 'todo', 'todo'] : ['done', 'failed', 'todo']
  if (stage === 'connected') return ['done', 'done', verified ? 'done' : 'current']
  return ['done', 'current', 'todo']
}

export type NeedId = 'number' | 'facebook' | 'details' | 'email'
export type NeedState = 'ok' | 'stopped' | 'plain'

/** Failures that mean the number itself is the problem. */
const NUMBER_STOPS = ['number-registered-elsewhere', 'number-connected-elsewhere', 'number-already-connected', 'onboarding-rejected']

/**
 * "What you need" next to a failure: which requirement stopped the connection, and which Trik knows is met. Only
 * the email is known for sure; the Facebook account and the business details are listed without a tick.
 */
export function connectNeeds(failure: string | null, emailVerified: boolean): { id: NeedId; state: NeedState }[] {
  return [
    { id: 'number', state: failure && NUMBER_STOPS.includes(failure) ? 'stopped' : 'plain' },
    { id: 'facebook', state: failure === 'onboarding-token-invalid' ? 'stopped' : 'plain' },
    { id: 'details', state: 'plain' },
    { id: 'email', state: !emailVerified || failure === 'email-not-verified' ? 'stopped' : 'ok' },
  ]
}

// ---------- coming back from a provider ----------

/** Query parameters a store platform's return carries (/settings/stores?shopify=connected…). */
export const STORE_RETURN_PARAMS = ['shopify', 'shopify_error', 'easyorders', 'woocommerce', 'woocommerce_error', 'sheets', 'sheets_error', 'connect', 'shop', 'claim', 'store'] as const
/** Query parameters a WhatsApp provider's return carries (/settings/whatsapp?state=…). */
export const WHATSAPP_RETURN_PARAMS = ['state', 'client', 'channels', 'error', 'error_description'] as const

const ORIGIN_KEY = (workspaceId: string) => `trik.onboarding.origin.${workspaceId}`
type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null
export type OriginKind = 'whatsapp' | 'store'

/** Remember (this tab only) that a connection was started from onboarding, so its return comes back here. */
export function saveOrigin(store: Store, workspaceId: string, kind: OriginKind, now: number = Date.now()): void {
  try {
    store?.setItem(ORIGIN_KEY(workspaceId), JSON.stringify({ kind, at: now }))
  } catch {
    // private mode: the return then lands in Settings, which finishes it just the same
  }
}

export function clearOrigin(store: Pick<Storage, 'removeItem'> | null, workspaceId: string): void {
  try {
    store?.removeItem(ORIGIN_KEY(workspaceId))
  } catch {
    // nothing kept
  }
}

/** Two hours: longer than a signup is valid for (one hour), short enough that an old visit never redirects. */
export const ORIGIN_TTL_MS = 2 * 3_600_000

/**
 * Where a provider's return should go instead of Settings: only for the page the provider sends people back to,
 * only when it carries that provider's parameters, and only when this tab started the connection from onboarding
 * a short while ago. The query is passed on unchanged (the onboarding page checks it exactly as Settings does).
 */
export function returnRedirect(path: string, query: Record<string, unknown>, store: Pick<Storage, 'getItem'> | null, workspaceId: string, now: number = Date.now()): string | null {
  const kind: OriginKind | null = path === '/settings/whatsapp' ? 'whatsapp' : path === '/settings/stores' ? 'store' : null
  if (!kind || !workspaceId) return null
  const params: readonly string[] = kind === 'whatsapp' ? WHATSAPP_RETURN_PARAMS : STORE_RETURN_PARAMS
  if (!params.some((k) => typeof query[k] === 'string' && query[k] !== '')) return null
  // a store arriving from Shopify's own install (?connect=shopify) was not started here
  if (kind === 'store' && query.connect !== undefined) return null
  try {
    const v: unknown = JSON.parse(store?.getItem(ORIGIN_KEY(workspaceId)) ?? 'null')
    if (!v || typeof v !== 'object') return null
    const o = v as { kind?: unknown; at?: unknown }
    if (o.kind !== kind || typeof o.at !== 'number' || now - o.at > ORIGIN_TTL_MS || now < o.at) return null
    return kind === 'whatsapp' ? '/onboarding/whatsapp' : '/onboarding/store'
  } catch {
    return null
  }
}
