/**
 * Per-account limit overrides (#424): how HQ lists, formats and changes a workspace's or an organization's limits.
 * Pure helpers, tested in tests/unit. The API decides: these only shape what is shown and what is sent.
 */
import { intlLocale, type ApiProblem } from './admin'

export type LimitScope = 'workspace' | 'organization'

/** One limit as the API returns it (AdminLimit): `value` is the effective one, an override or the default. */
export interface LimitView {
  key: string
  scope: LimitScope
  value: number
  default: number
  ceiling: number
  source: 'override' | 'plan' | 'default'
  /** the plan the default comes from (the daily broadcast limit where billing is on) */
  plan?: string | null
  /** both fields null once that staff account is deleted */
  overridden_by?: { id?: string | null; email?: string | null } | null
  reason?: string | null
  updated_at?: string | null
}

export const LIMIT_MAX = 1_000_000
export const LIMIT_REASON_MIN = 3
export const LIMIT_REASON_MAX = 500

/** The keys this screen knows, in the order shown. A key from a newer API still shows (by its name), after these. */
export const LIMIT_KEYS: Record<LimitScope, readonly string[]> = {
  workspace: ['max_open_invitations', 'broadcast_daily_cap'],
  organization: ['max_workspaces_per_organization'],
}

/** The limits of one scope, known keys first in their order, unknown ones after (by name). */
export function sortLimits<T extends { key: string; scope: string }>(limits: readonly T[], scope: LimitScope): T[] {
  const order = LIMIT_KEYS[scope]
  const rank = (key: string) => (order.includes(key) ? order.indexOf(key) : order.length)
  return limits.filter((l) => l.scope === scope).sort((a, b) => rank(a.key) - rank(b.key) || a.key.localeCompare(b.key))
}

/** The i18n keys of a limit's label and explanation; null for a key this screen doesn't know (show the key itself). */
export function limitText(key: string): { label: string; hint: string } | null {
  const known = LIMIT_KEYS.workspace.includes(key) || LIMIT_KEYS.organization.includes(key)
  return known ? { label: `limits.keys.${key}.label`, hint: `limits.keys.${key}.hint` } : null
}

/** A limit as text: Western digits in both languages (the brand book), grouped ("1,000,000"). */
export function formatLimit(n: number | null | undefined, locale: string): string {
  if (n === null || n === undefined || !Number.isFinite(n)) return '–'
  return new Intl.NumberFormat(intlLocale(locale), { maximumFractionDigits: 0 }).format(n)
}

export type ParsedLimit = { ok: true; value: number } | { ok: false; error: 'empty' | 'integer' | 'range' }

/**
 * What staff typed as a whole number from 0 to 1,000,000. Arabic-Indic and Persian digits (an Arabic keyboard) and
 * thousands separators are accepted; decimals, signs and words are not.
 */
export function parseLimitInput(text: string): ParsedLimit {
  const western = text
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/[\s,٬]/g, '')
  if (western === '') return { ok: false, error: 'empty' }
  if (/^-\d+$/.test(western)) return { ok: false, error: 'range' }
  if (!/^\d+$/.test(western)) return { ok: false, error: 'integer' }
  const value = Number(western)
  return value > LIMIT_MAX ? { ok: false, error: 'range' } : { ok: true, value }
}

/** Is the reason long enough to send (3 to 500 characters, trimmed)? */
export function limitReasonValid(reason: string): boolean {
  const n = reason.trim().length
  return n >= LIMIT_REASON_MIN && n <= LIMIT_REASON_MAX
}

/** The PUT body: a value, or null to go back to the default; the reason trimmed. */
export function limitBody(value: number | null, reason: string): { value: number | null; reason: string } {
  return { value, reason: reason.trim() }
}

/** Only the owner (platform.limits.above_ceiling) may set a value above the ceiling: warn before sending. */
export function aboveCeiling(value: number | null, ceiling: number): boolean {
  return value !== null && value > ceiling
}

/** The warning in the limit dialog: above the ceiling and raising the value (lowering an owner-set value that is still above the ceiling is allowed for admins). */
export function raisesAboveCeiling(value: number | null, current: number, ceiling: number): boolean {
  return aboveCeiling(value, ceiling) && value! > current
}

/** Where the effective value comes from, as an i18n key and its parameters. */
export function limitSource(l: LimitView, ago: (iso: string) => string): { key: string; params: Record<string, string> } {
  if (l.source === 'plan') return { key: 'limits.source.planLine', params: { plan: l.plan ?? '–' } }
  if (l.source !== 'override') return { key: 'limits.source.defaultLine', params: {} }
  const when = l.updated_at ? ago(l.updated_at) : '–'
  const by = l.overridden_by?.email
  return by ? { key: 'limits.source.overrideBy', params: { by, when } } : { key: 'limits.source.overrideByDeleted', params: { when } }
}

/** A failed change or load as a message: an i18n key (with parameters), or the API's own text for a validation error. */
export type LimitMessage = { key: string; params?: Record<string, string> } | { text: string }

export function limitError(p: ApiProblem, ceiling?: string): LimitMessage {
  if (p.code === 'limit-above-ceiling') return { key: 'limits.errors.aboveCeiling', params: { c: ceiling ?? '–' } }
  if (p.code === 'step-up-required') return { key: 'limits.errors.stepUp' }
  if (p.code === 'unknown-limit-key') return { key: 'limits.errors.unknownKey' }
  if (p.status === 403) return { key: 'limits.errors.forbidden' }
  if (p.status === 422) {
    const first = Object.values(p.errors ?? {})[0]?.[0] ?? p.detail
    return first ? { text: first } : { key: 'limits.errors.invalid' }
  }
  if (p.code === 'network') return { key: 'errors.network' }
  return { key: 'errors.generic' }
}
