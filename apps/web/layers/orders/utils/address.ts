/**
 * Pure helpers for address capture (#108–#110): the confidence badge, the "paste an address" box, the district
 * picker and the "Ask for address" action. Tested in tests/unit/address.spec.ts.
 */
import type { AddressForm } from './orders'

export interface AddressReason { code?: string; points?: number; ar?: string; en?: string }
export interface DistrictLike { code?: string; governorate?: string; kind?: string; name_ar?: string; name_en?: string }
export interface AddressCheckLike {
  confidence?: number
  low?: boolean
  low_below?: number
  reasons?: AddressReason[]
  suggestion?: Partial<Record<keyof AddressForm, string | null>> | null
  district?: DistrictLike | null
}
export interface ScoredAddress { confidence?: number | null; check?: AddressCheckLike | null }

export type ConfidenceLevel = 'low' | 'fair' | 'good'
export interface Confidence { score: number; level: ConfidenceLevel; lowBelow: number; reasons: AddressReason[] }

/** Above this an address reads as "Good"; between the seller's line and it, "Fair". */
export const GOOD_CONFIDENCE = 80

/**
 * What the badge shows for an address: the score (0–100), its level against the workspace's line (`low_below`, 60
 * by default) and the reasons, biggest effect first. Null until the address is scored.
 */
export function addressConfidence(a: ScoredAddress | null | undefined): Confidence | null {
  const score = a?.confidence ?? a?.check?.confidence
  if (score === null || score === undefined || !Number.isFinite(score)) return null
  const lowBelow = a?.check?.low_below ?? 60
  const low = a?.check?.low ?? score < lowBelow
  const reasons = [...(a?.check?.reasons ?? [])].filter((r) => r.points).sort((x, y) => Math.abs(y.points ?? 0) - Math.abs(x.points ?? 0))
  return { score: Math.max(0, Math.min(100, Math.round(score))), level: low ? 'low' : score >= GOOD_CONFIDENCE ? 'good' : 'fair', lowBelow, reasons }
}

/** Badge tone per level (the label and the number say it too: never colour alone). */
export const CONFIDENCE_TONE = { low: 'warning', fair: 'neutral', good: 'success' } as const

/**
 * Fill the form from what the normaliser read (POST /addresses/parse). By default only the empty fields are filled:
 * what the seller typed stays (`skipped` lists the typed fields the reading disagrees with, for "Replace all").
 * With `replace`, what it found overwrites what was typed. Fields it did not find are always kept. `raw` becomes
 * the pasted text. Returns the new form and which fields changed.
 */
export function applyParsed(form: AddressForm, check: AddressCheckLike | null | undefined, pasted: string, replace = false): { form: AddressForm; filled: (keyof AddressForm)[]; skipped: (keyof AddressForm)[] } {
  const next: AddressForm = { ...form, raw: pasted.trim() || form.raw }
  const filled: (keyof AddressForm)[] = []
  const skipped: (keyof AddressForm)[] = []
  const s = check?.suggestion ?? {}
  for (const k of ['governorate', 'area', 'street', 'building', 'floor', 'apartment', 'landmark'] as const) {
    const v = typeof s[k] === 'string' ? s[k]!.trim() : ''
    if (!v || v === form[k]) continue
    if (replace || !String(form[k] ?? '').trim()) {
      next[k] = v
      filled.push(k)
    } else {
      skipped.push(k)
    }
  }
  return { form: next, filled, skipped }
}

/** The name people read for a district in the UI's language (the other language as a fallback). */
export const districtName = (d: DistrictLike, locale: string): string => (locale === 'ar' ? d.name_ar || d.name_en : d.name_en || d.name_ar) || d.code || ''

/**
 * Options for the district select of one governorate, sorted by name. The value is the Arabic name: it is what goes
 * on the order (couriers read Arabic), and what the normaliser writes too.
 */
export function districtOptions(districts: readonly DistrictLike[], locale: string): { value: string; label: string }[] {
  const seen = new Set<string>()
  return districts
    .filter((d) => d.name_ar && !seen.has(d.name_ar) && !!seen.add(d.name_ar))
    .map((d) => ({ value: d.name_ar!, label: districtName(d, locale) }))
    .sort((a, b) => a.label.localeCompare(b.label, locale))
}

/** Which district of the list an area text names (Arabic or English name, ignoring case and outer spaces), if any. */
export function matchDistrict<D extends DistrictLike>(area: string, districts: readonly D[]): D | null {
  const v = area.trim().toLowerCase()
  if (!v) return null
  return districts.find((d) => d.name_ar?.trim() === area.trim() || d.name_en?.trim().toLowerCase() === v) ?? null
}

export interface ProblemLike { status: number; code: string }

/**
 * The message for a failed "Ask for address" (POST /orders/{id}/address-request), as an i18n key under
 * `orders.ask.errors`, or null when the general message for the problem says it best.
 */
export function addressRequestErrorKey(p: ProblemLike): string | null {
  if (p.status === 409 && ['window-closed', 'order-not-pending', 'no-number', 'address-request-busy'].includes(p.code)) return `orders.ask.errors.${p.code}`
  if (p.status === 409) return 'orders.ask.errors.order-not-pending'
  if (p.status === 403) return p.code === 'email-not-verified' ? null : 'orders.ask.errors.forbidden'
  if (p.status === 429) return 'orders.ask.errors.rate-limited'
  return null
}

export interface AddressRequestLike { status?: string; outcome?: string | null; channel?: string; replies?: number }

/** Where the latest request stands, as an i18n key under `orders.ask.state`, and whether asking again makes sense. */
export function addressRequestState(r: AddressRequestLike | null | undefined): { key: string; tone: 'info' | 'success' | 'warning' | 'neutral'; open: boolean } | null {
  if (!r?.status) return null
  if (r.status === 'awaiting') return { key: (r.replies ?? 0) > 0 ? 'orders.ask.state.followUp' : 'orders.ask.state.awaiting', tone: 'info', open: true }
  if (r.status === 'completed') return { key: r.outcome === 'fixed_by_agent' ? 'orders.ask.state.fixedByAgent' : 'orders.ask.state.captured', tone: 'success', open: false }
  if (r.status === 'escalated') return { key: r.outcome === 'address_no_reply' ? 'orders.ask.state.noReply' : 'orders.ask.state.unclear', tone: 'warning', open: false }
  return { key: 'orders.ask.state.cancelled', tone: 'neutral', open: false }
}
