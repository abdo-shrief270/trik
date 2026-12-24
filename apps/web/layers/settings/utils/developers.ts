/**
 * Pure logic of Settings › Developers (S28): scopes and events in groups, a key's form, and the usage table. Tested in
 * tests/unit/developers.spec.ts. Keys and secrets are never kept here: SettingsSecret shows them once.
 */
import type { components } from '~/types/api'
import { dayOf, endOfDay } from './selling'

export type ApiKey = components['schemas']['DeveloperApiKey']
export type Webhook = components['schemas']['DeveloperWebhook']
export type Delivery = components['schemas']['DeveloperWebhookDelivery']

/** "orders:write" → "orders", "contacts.pii" → "contacts", "order.created" → "order". */
export const groupOf = (name: string): string => name.split(/[:.]/)[0] ?? name
export function grouped(names: readonly string[]): { group: string; names: string[] }[] {
  const out = new Map<string, string[]>()
  for (const n of names) out.set(groupOf(n), [...(out.get(groupOf(n)) ?? []), n])
  return [...out].map(([group, list]) => ({ group, names: list }))
}
/** "orders:write +3": what a row has room for. */
export const firstAndMore = (names: readonly string[]): { first: string; more: number } => ({ first: names[0] ?? '—', more: Math.max(0, names.length - 1) })

export interface KeyForm { name: string; mode: 'live' | 'test'; scopes: string[]; ips: string; perMinute: string; perMonth: string; expires: string }
export const keyForm = (k: ApiKey | null, timeZone?: string): KeyForm => ({
  name: k?.name ?? '', mode: k?.mode ?? 'live', scopes: [...(k?.scopes ?? [])], ips: (k?.ip_allowlist ?? []).join('\n'), perMinute: k?.rate_limit_per_minute ? String(k.rate_limit_per_minute) : '', perMonth: k?.monthly_quota ? String(k.monthly_quota) : '', expires: dayOf(k?.expires_at, timeZone),
})
export const ipLines = (text: string): string[] => [...new Set(text.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean))]
/** An address or a range, roughly: the API checks it exactly. */
const IP = /^(\d{1,3}(\.\d{1,3}){3}(\/\d{1,2})?|[0-9a-f:]{2,39}(\/\d{1,3})?)$/i
export type KeyErrors = Partial<Record<'name' | 'scopes' | 'ips' | 'perMinute' | 'perMonth', true>>
const count = (v: string, max: number) => !v.trim() || (/^\d+$/.test(v.trim()) && Number(v) >= 1 && Number(v) <= max)
export function validateKey(f: KeyForm): KeyErrors {
  const e: KeyErrors = {}
  const ips = ipLines(f.ips)
  if (!f.name.trim()) e.name = true
  if (!f.scopes.length) e.scopes = true
  if (ips.length > 20 || ips.some((i) => !IP.test(i))) e.ips = true
  if (!count(f.perMinute, 1200)) e.perMinute = true
  if (!count(f.perMonth, 2_000_000_000)) e.perMonth = true
  return e
}
export function keyBody(f: KeyForm) {
  const ips = ipLines(f.ips)
  return { name: f.name.trim(), scopes: f.scopes as ApiKey['scopes'], ip_allowlist: ips.length ? ips : null, rate_limit_per_minute: f.perMinute.trim() ? Number(f.perMinute) : null, monthly_quota: f.perMonth.trim() ? Number(f.perMonth) : null }
}
/** The mode and the end are chosen once. */
export const newKeyBody = (f: KeyForm, timeZone?: string) => ({ ...keyBody(f), mode: f.mode, expires_at: f.expires ? endOfDay(f.expires, timeZone) : null })

export const hostOf = (url: string): string => { try { return new URL(url).host } catch { return url } }

export interface UsageRow { key_id?: string; name?: string | null; prefix?: string | null; month?: string; requests?: number }
/** Rows per key and month → the months that exist (oldest first) and one line per key, the busiest first. */
export function usageTable(rows: readonly UsageRow[]): { months: string[]; keys: { id: string; name: string; counts: Record<string, number> }[] } {
  const months = [...new Set(rows.map((r) => r.month ?? '').filter(Boolean))].sort()
  const keys = new Map<string, { id: string; name: string; counts: Record<string, number> }>()
  for (const r of rows) {
    if (!r.key_id || !r.month) continue
    const k = keys.get(r.key_id) ?? { id: r.key_id, name: r.name || r.prefix || '—', counts: {} }
    k.counts[r.month] = (k.counts[r.month] ?? 0) + (r.requests ?? 0)
    keys.set(r.key_id, k)
  }
  const last = months.at(-1) ?? ''
  return { months, keys: [...keys.values()].sort((a, b) => (b.counts[last] ?? 0) - (a.counts[last] ?? 0)) }
}
