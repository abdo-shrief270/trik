/**
 * Workspace settings logic (#92): the time zone list with its search, and the currencies the API accepts. Pure,
 * tested in tests/unit/workspaceSettings.spec.ts.
 */

import { toWesternDigits } from '../../ui/utils/format'

/** The currencies PATCH /workspace/settings takes (the contract's enum), in the order the picker lists them. */
export const CURRENCIES = ['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'USD', 'EUR'] as const
export type Currency = (typeof CURRENCIES)[number]

/** Where Trik's sellers are: listed first, before the rest of the world. */
export const COMMON_ZONES = ['Africa/Cairo', 'Asia/Riyadh', 'Asia/Dubai', 'Asia/Kuwait', 'Asia/Qatar', 'Asia/Bahrain', 'Asia/Muscat', 'Asia/Amman'] as const

/** Every IANA zone the browser knows, the common ones first. `current` is kept even if the browser does not list it. */
export function timeZones(current?: string | null, supported: () => string[] = () => Intl.supportedValuesOf('timeZone')): string[] {
  let all: string[] = []
  try { all = supported() } catch { /* an old browser: the common zones only */ }
  const rest = all.filter((z) => !(COMMON_ZONES as readonly string[]).includes(z))
  const list = [...COMMON_ZONES, ...rest]
  return current && !list.includes(current) ? [current, ...list] : list
}

const fold = (s: string) => s.toLowerCase().replace(/[_/\s-]+/g, ' ').trim()

/**
 * The zones a search matches: any part of the name, without caring about case, "_" or "/" ("new york", "cairo",
 * "asia/du"), or an offset as typed ("+2", "utc+3"). `selected` always stays in the list, so the picker never
 * loses the value it shows.
 */
export function searchZones(zones: readonly string[], query: string, label: (zone: string) => string, selected?: string): string[] {
  const q = fold(toWesternDigits(query))
  if (!q) return [...zones]
  const offset = toWesternDigits(query).toLowerCase().replace(/\s+/g, '').replace(/^(utc|gmt)/, '').replace(/^-/, '−')
  const hits = zones.filter((z) => fold(z).includes(q) || (/^[+−]\d/.test(offset) && label(z).replace('UTC', '') === offset))
  return selected && !hits.includes(selected) && zones.includes(selected) ? [selected, ...hits] : hits
}

/** "Africa/Cairo" → "Africa / Cairo" (underscores are spaces in IANA names). */
export function zoneName(zone: string): string {
  return zone.replace(/_/g, ' ').replace(/\//g, ' / ')
}

/** What changed, as the body for PATCH /workspace/settings (only the changed fields); null when nothing did. */
export function settingsPatch(saved: { timezone?: string; currency?: string }, draft: { timezone: string; currency: string }): { timezone?: string; currency?: Currency } | null {
  const body: { timezone?: string; currency?: Currency } = {}
  if (draft.timezone && draft.timezone !== saved.timezone) body.timezone = draft.timezone
  if (draft.currency !== saved.currency && (CURRENCIES as readonly string[]).includes(draft.currency)) body.currency = draft.currency as Currency
  return Object.keys(body).length ? body : null
}
