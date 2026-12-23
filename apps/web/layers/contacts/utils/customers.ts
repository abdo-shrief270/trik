/**
 * The customers screens (#73, #74, #79, #72, #77, #55, #78, #61): what the pages decide without the network.
 * Pure, tested in tests/unit/customers.spec.ts.
 */
import type { components } from '~/types/api'
import type { IconName } from '../../ui/utils/icons'
import { toWesternDigits } from '../../ui/utils/format'

export type ContactProfile = components['schemas']['ContactProfile']
export type ContactFlag = components['schemas']['ContactFlag']
export type CustomerValue = components['schemas']['CustomerValue']
export type AttributeDefinition = components['schemas']['ContactAttributeDefinition']
export type AttributeType = AttributeDefinition['type']
export type TimelineEvent = components['schemas']['ContactTimelineEvent']
export type ImportReport = components['schemas']['ContactImportReport']
export type ContactExport = components['schemas']['ContactExport']
type BadgeTone = 'neutral' | 'indigo' | 'info' | 'success' | 'warning' | 'danger' | 'ink'

// ---- masked personal data (#85) ---------------------------------------------------------------------------------------

/** A phone or email the API masked (`+2010••••5678`, `m•••@example.com`) for someone without `contacts.pii.view`. */
export function isMasked(value: string | null | undefined): boolean {
  return !!value && value.includes('•')
}

/** A phone as the screen shows it: grouped when it is whole, as the API sent it when masked. Always LTR. */
export function shownPhone(phone: string | null | undefined, format: (digits: string) => string): string {
  if (!phone) return '—'
  return isMasked(phone) ? phone : format(phone)
}

// ---- value and tiers (#74) --------------------------------------------------------------------------------------------

/** VIP is the brand's indigo, a regular customer is calm, a new one has no badge worth a colour. Never lime. */
export function tierTone(tier: CustomerValue['tier']): BadgeTone {
  return tier === 'vip' ? 'indigo' : tier === 'regular' ? 'info' : 'neutral'
}

/** A refusal rate worth a warning colour: a quarter of the orders that reached the door, or more. */
export function refusalTone(rate: number | null | undefined): 'default' | 'warning' | 'danger' {
  if (rate === null || rate === undefined) return 'default'
  return rate >= 0.5 ? 'danger' : rate >= 0.25 ? 'warning' : 'default'
}

// ---- flags (#79) ------------------------------------------------------------------------------------------------------

export function flagTone(code: ContactFlag['code']): BadgeTone {
  return code === 'manual' ? 'warning' : 'danger'
}
export function manualFlag(flags: readonly ContactFlag[] | null | undefined): ContactFlag | null {
  return flags?.find((f) => f.code === 'manual') ?? null
}
/** The numbers behind a `refusals` flag (`refused` of `finished`), when the API sent them. */
export function refusalFacts(flag: ContactFlag): { refused: number; finished: number } | null {
  const refused = flag.data?.refused
  const finished = flag.data?.finished
  return flag.code === 'refusals' && typeof refused === 'number' && typeof finished === 'number' ? { refused, finished } : null
}

// ---- the list's filters and search (#555) ------------------------------------------------------------------------------

export type TierFilter = CustomerValue['tier']
export type FlagFilter = ContactFlag['code'] | 'any'
export type ConsentFilter = 'granted' | 'revoked' | 'none'
export const TIERS: readonly TierFilter[] = ['vip', 'regular', 'new']
export const FLAG_FILTERS: readonly FlagFilter[] = ['any', 'refusals', 'high_risk_order', 'manual']
export const CONSENT_FILTERS: readonly ConsentFilter[] = ['granted', 'revoked', 'none']

/** What narrows the customers list, besides the search box. Null: not filtered by it. */
export interface CustomerFilters {
  blocked: boolean
  tier: TierFilter | null
  flag: FlagFilter | null
  marketing: ConsentFilter | null
  utility: ConsentFilter | null
  /** W10: an inbox tag's id. */
  tag: string | null
}
export const NO_CUSTOMER_FILTERS: CustomerFilters = { blocked: false, tier: null, flag: null, marketing: null, utility: null, tag: null }

const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i
const oneOf = <T extends string>(list: readonly T[], value: unknown): T | null => (typeof value === 'string' && (list as readonly string[]).includes(value) ? (value as T) : null)

/** The filters in the address (?blocked=1&tier=vip&flag=any&mc=granted&uc=none&tag=<id>); anything unknown is ignored. */
export function customerFiltersFromQuery(query: Readonly<Record<string, unknown>>): CustomerFilters {
  return {
    blocked: query.blocked === '1' || query.blocked === 'true',
    tier: oneOf(TIERS, query.tier),
    flag: oneOf(FLAG_FILTERS, query.flag),
    marketing: oneOf(CONSENT_FILTERS, query.mc),
    utility: oneOf(CONSENT_FILTERS, query.uc),
    tag: typeof query.tag === 'string' && UUID.test(query.tag) ? query.tag.toLowerCase() : null,
  }
}
/** The same filters as address parameters (undefined: left out). */
export function customerFiltersToRoute(f: CustomerFilters): Record<'blocked' | 'tier' | 'flag' | 'mc' | 'uc' | 'tag', string | undefined> {
  return { blocked: f.blocked ? '1' : undefined, tier: f.tier ?? undefined, flag: f.flag ?? undefined, mc: f.marketing ?? undefined, uc: f.utility ?? undefined, tag: f.tag ?? undefined }
}
/** How many filters are on, besides the block list. */
export function customerFilterCount(f: CustomerFilters): number {
  return [f.tier, f.flag, f.marketing, f.utility, f.tag].filter(Boolean).length
}

export const NAME_SEARCH_MIN = 2
export const NAME_SEARCH_MAX = 100
const PHONE_SEARCH_MIN = 4
/**
 * What the one search box asks for. Text is a name (`q`, 2 characters or more: everyone may). Digits are a phone
 * number or its start (`phone`, 4 digits or more), only for people who see whole numbers (#85): for the others
 * `phoneOff` says why nothing is asked.
 */
export type CustomerSearch =
  | { state: 'empty' }
  | { state: 'short'; kind: 'name' | 'phone' }
  | { state: 'phoneOff' }
  | { state: 'ready'; kind: 'name'; q: string }
  | { state: 'ready'; kind: 'phone'; phone: string }

export function customerSearch(typed: string | null | undefined, seesPhones: boolean): CustomerSearch {
  const text = toWesternDigits((typed ?? '').trim())
  if (!text) return { state: 'empty' }
  if (/^\+?[\d\s().-]+$/.test(text)) {
    if (!seesPhones) return { state: 'phoneOff' }
    const digits = text.replace(/\D/g, '')
    if (digits.length < PHONE_SEARCH_MIN) return { state: 'short', kind: 'phone' }
    return { state: 'ready', kind: 'phone', phone: `${text.startsWith('+') ? '+' : ''}${digits}`.slice(0, 40) }
  }
  const q = text.replace(/\s+/g, ' ')
  if ([...q].length < NAME_SEARCH_MIN) return { state: 'short', kind: 'name' }
  return { state: 'ready', kind: 'name', q: [...q].slice(0, NAME_SEARCH_MAX).join('') }
}

/** What the list and an export are asked with: only what is on. `consent` goes as `consent[marketing]=granted`. */
export interface CustomersQuery {
  blocked?: true
  tier?: TierFilter
  flag?: FlagFilter
  consent?: { marketing?: ConsentFilter; utility?: ConsentFilter }
  tag?: string
  q?: string
  phone?: string
}
export function customersQuery(f: CustomerFilters, search: CustomerSearch = { state: 'empty' }): CustomersQuery {
  const consent = { ...(f.marketing ? { marketing: f.marketing } : {}), ...(f.utility ? { utility: f.utility } : {}) }
  return {
    ...(f.blocked ? { blocked: true as const } : {}),
    ...(f.tier ? { tier: f.tier } : {}),
    ...(f.flag ? { flag: f.flag } : {}),
    ...(Object.keys(consent).length ? { consent } : {}),
    ...(f.tag ? { tag: f.tag } : {}),
    ...(search.state === 'ready' && search.kind === 'name' ? { q: search.q } : {}),
    ...(search.state === 'ready' && search.kind === 'phone' ? { phone: search.phone } : {}),
  }
}
/** One filter that is on, for a chip: which one and its value (the page puts the words on it). */
export type CustomerFilterChip =
  | { id: 'blocked' }
  | { id: 'tier'; value: TierFilter }
  | { id: 'flag'; value: FlagFilter }
  | { id: 'marketing' | 'utility'; value: ConsentFilter }
  | { id: 'q' | 'phone' | 'tag'; value: string }

/** The filters of a query (the list's, or a saved export's `filters`) as chips, known values only. */
export function customerFilterChips(filters: CustomersQuery | Readonly<Record<string, unknown>>): CustomerFilterChip[] {
  const query = filters as Readonly<Record<string, unknown>>
  const out: CustomerFilterChip[] = []
  const consent = (query.consent && typeof query.consent === 'object' ? query.consent : {}) as Record<string, unknown>
  if (query.blocked === true) out.push({ id: 'blocked' })
  const tier = oneOf(TIERS, query.tier)
  if (tier) out.push({ id: 'tier', value: tier })
  const flag = oneOf(FLAG_FILTERS, query.flag)
  if (flag) out.push({ id: 'flag', value: flag })
  for (const purpose of ['marketing', 'utility'] as const) {
    const value = oneOf(CONSENT_FILTERS, consent[purpose])
    if (value) out.push({ id: purpose, value })
  }
  if (typeof query.tag === 'string' && query.tag) out.push({ id: 'tag', value: query.tag })
  if (typeof query.q === 'string' && query.q) out.push({ id: 'q', value: query.q })
  if (typeof query.phone === 'string' && query.phone) out.push({ id: 'phone', value: query.phone })
  return out
}

/** What "Save as segment" sends: the list's filters without the search, which is not a rule (null: nothing to save). */
export function segmentFilters(f: CustomerFilters): Omit<CustomersQuery, 'q' | 'phone'> | null {
  const query = customersQuery(f)
  return Object.keys(query).length ? query : null
}

// ---- chips (W10, W11) ---------------------------------------------------------------------------------------------------

/** VIP is indigo, a regular customer is neutral, a new one is an outline. */
export const tierChip = (tier: CustomerValue['tier']): 'info' | 'mute' | 'out' => (tier === 'vip' ? 'info' : tier === 'regular' ? 'mute' : 'out')
/** Refusing orders is a problem; a risky open order and the team's own flag ask for attention. */
export const flagChip = (code: ContactFlag['code']): 'bad' | 'warn' => (code === 'refusals' ? 'bad' : 'warn')
export type ChipToneOf = 'ok' | 'warn' | 'bad' | 'info' | 'mute' | 'trik'
/** An order's status as a chip: lime only for a confirmed one. */
export function orderChip(status: string): ChipToneOf {
  if (status === 'confirmed') return 'trik'
  if (status === 'ready_to_ship' || status === 'shipped' || status === 'delivered') return 'ok'
  if (status === 'awaiting_deposit' || status === 'confirming') return 'warn'
  return status === 'cancelled' || status === 'returned' ? 'bad' : 'info'
}

/** An import's progress as a share (0–1): null until the file is read, or when there is nothing to count. */
export function importProgress(progress: { processed: number; total: number | null } | null | undefined): number | null {
  if (!progress || !progress.total) return null
  return Math.max(0, Math.min(1, progress.processed / progress.total))
}

// ---- custom attributes: the schema form (Settings › Custom fields) ------------------------------------------------------

export const ATTRIBUTE_TYPES: readonly AttributeType[] = ['text', 'number', 'date', 'select']
export const ATTRIBUTES_MAX = 50
export const ATTRIBUTE_LABEL_MAX = 80
export const ATTRIBUTE_OPTIONS_MAX = 50
export const ATTRIBUTE_OPTION_MAX = 80
export const ATTRIBUTE_TEXT_MAX = 500
const KEY = /^[a-z][a-z0-9_]{0,39}$/

/** One row of the schema form. `options` is the text of the options box, one per line. `saved`: the key can't change. */
export interface AttributeRow {
  id: string
  key: string
  label: string
  type: AttributeType
  options: string
  saved: boolean
}
export type AttributeFieldError = 'required' | 'tooLong' | 'keyFormat' | 'keyTaken' | 'optionsRequired' | 'optionsTooMany' | 'optionTooLong' | 'optionRepeated'
export interface AttributeRowErrors { label?: AttributeFieldError; key?: AttributeFieldError; options?: AttributeFieldError }

/** The options box as a list: one per line (or comma), trimmed, blanks dropped. */
export function parseOptions(text: string): string[] {
  return text.split(/[\n,،]/).map((o) => o.trim()).filter(Boolean)
}

/**
 * A key for a new field from its label: Latin letters and digits become `snake_case`; a label with none (Arabic)
 * gets `field_<n>`. Never one that is taken.
 */
export function attributeKey(label: string, taken: readonly string[]): string {
  let base = toWesternDigits(label).toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 36)
  if (base && !/^[a-z]/.test(base)) base = `f_${base}`.slice(0, 36)
  if (base && !taken.includes(base)) return base
  for (let n = base ? 2 : 1; ; n++) {
    const key = base ? `${base}_${n}` : `field_${n}`
    if (!taken.includes(key)) return key
  }
}

/** What is wrong with each row (by row id); an empty object means the form can be saved. Mirrors the API's rules. */
export function validateAttributes(rows: readonly AttributeRow[]): Record<string, AttributeRowErrors> {
  const out: Record<string, AttributeRowErrors> = {}
  const keys = rows.map((r) => r.key.trim())
  rows.forEach((row, i) => {
    const e: AttributeRowErrors = {}
    const label = row.label.trim()
    if (!label) e.label = 'required'
    else if ([...label].length > ATTRIBUTE_LABEL_MAX) e.label = 'tooLong'
    const key = keys[i]!
    if (!key) e.key = 'required'
    else if (!KEY.test(key)) e.key = 'keyFormat'
    else if (keys.indexOf(key) !== i) e.key = 'keyTaken'
    if (row.type === 'select') {
      const options = parseOptions(row.options)
      const lower = options.map((o) => o.toLowerCase())
      if (!options.length) e.options = 'optionsRequired'
      else if (options.length > ATTRIBUTE_OPTIONS_MAX) e.options = 'optionsTooMany'
      else if (options.some((o) => [...o].length > ATTRIBUTE_OPTION_MAX)) e.options = 'optionTooLong'
      else if (lower.some((o, n) => lower.indexOf(o) !== n)) e.options = 'optionRepeated'
    }
    if (Object.keys(e).length) out[row.id] = e
  })
  return out
}

export function attributeRows(defs: readonly AttributeDefinition[]): AttributeRow[] {
  return defs.map((d, i) => ({ id: `saved-${i}-${d.key}`, key: d.key, label: d.label, type: d.type, options: d.options.join('\n'), saved: true }))
}
/** The body of `PUT /contacts/attributes`: the rows in their order. */
export function attributePayload(rows: readonly AttributeRow[]): AttributeDefinition[] {
  return rows.map((r) => ({ key: r.key.trim(), label: r.label.trim(), type: r.type, options: r.type === 'select' ? parseOptions(r.options) : [] }))
}
/** Move a row one place up (-1) or down (+1); the same list when it is already at the edge. */
export function moveRow<T>(rows: readonly T[], index: number, by: -1 | 1): T[] {
  const to = index + by
  if (index < 0 || index >= rows.length || to < 0 || to >= rows.length) return [...rows]
  const next = [...rows]
  ;[next[index], next[to]] = [next[to]!, next[index]!]
  return next
}

// ---- custom attributes: one customer's values (the profile form) ------------------------------------------------------

export type AttributeValueError = 'tooLong' | 'number' | 'date' | 'option'

/** The form's text for a stored value. */
export function attributeText(value: string | number | null | undefined): string {
  return value === null || value === undefined ? '' : String(value)
}
/** What is wrong with a typed value (an empty one is fine: it clears the field). */
export function attributeValueError(def: AttributeDefinition, text: string): AttributeValueError | null {
  const v = toWesternDigits(text.trim())
  if (!v) return null
  if (def.type === 'text') return [...v].length > ATTRIBUTE_TEXT_MAX ? 'tooLong' : null
  if (def.type === 'number') return /^-?\d+([.,]\d+)?$/.test(v) ? null : 'number'
  if (def.type === 'date') return /^\d{4}-\d{2}-\d{2}$/.test(v) && !Number.isNaN(Date.parse(v)) ? null : 'date'
  return def.options.some((o) => o.toLowerCase() === v.toLowerCase()) ? null : 'option'
}
/**
 * The `attributes` of a PATCH: only what changed; a cleared field goes as null (the API removes the key).
 * Numbers go as numbers. Null when nothing changed.
 */
export function attributePatch(defs: readonly AttributeDefinition[], before: Readonly<Record<string, string | number>>, form: Readonly<Record<string, string>>): Record<string, string | number | null> | null {
  const patch: Record<string, string | number | null> = {}
  for (const def of defs) {
    const was = attributeText(before[def.key])
    const now = toWesternDigits((form[def.key] ?? '').trim())
    if (now === was) continue
    if (!now) patch[def.key] = null
    else if (def.type === 'number') patch[def.key] = Number(now.replace(',', '.'))
    else patch[def.key] = now
  }
  return Object.keys(patch).length ? patch : null
}

// ---- the timeline (#77) -----------------------------------------------------------------------------------------------

export type TimelineKind = 'conversation' | 'order' | 'consent' | 'campaign' | 'note' | 'profile' | 'crm'
export interface TimelineLook { kind: TimelineKind; icon: IconName; tone: 'neutral' | 'info' | 'success' | 'warning' | 'danger' }

const LOOK: Record<TimelineEvent['type'], TimelineLook> = {
  conversation_opened: { kind: 'conversation', icon: 'inbox', tone: 'info' },
  conversation_closed: { kind: 'conversation', icon: 'inbox', tone: 'neutral' },
  order_created: { kind: 'order', icon: 'orders', tone: 'info' },
  order_confirmed: { kind: 'order', icon: 'checkCircle', tone: 'success' },
  order_shipped: { kind: 'order', icon: 'truck', tone: 'info' },
  order_delivered: { kind: 'order', icon: 'check', tone: 'success' },
  order_returned: { kind: 'order', icon: 'refresh', tone: 'danger' },
  order_cancelled: { kind: 'order', icon: 'x', tone: 'neutral' },
  consent_granted: { kind: 'consent', icon: 'bell', tone: 'success' },
  consent_revoked: { kind: 'consent', icon: 'bell', tone: 'danger' },
  campaign_message: { kind: 'campaign', icon: 'megaphone', tone: 'neutral' },
  contact_updated: { kind: 'profile', icon: 'user', tone: 'neutral' },
  contact_blocked: { kind: 'profile', icon: 'ban', tone: 'danger' },
  contact_unblocked: { kind: 'profile', icon: 'ban', tone: 'neutral' },
  contact_flagged: { kind: 'profile', icon: 'flag', tone: 'warning' },
  contact_unflagged: { kind: 'profile', icon: 'flag', tone: 'neutral' },
  contact_imported: { kind: 'profile', icon: 'upload', tone: 'neutral' },
  note: { kind: 'note', icon: 'note', tone: 'warning' },
  // CRM depth (WP27): deals, tasks and merges
  contact_deal_created: { kind: 'crm', icon: 'star', tone: 'info' },
  contact_deal_moved: { kind: 'crm', icon: 'star', tone: 'neutral' },
  contact_deal_won: { kind: 'crm', icon: 'star', tone: 'success' },
  contact_deal_lost: { kind: 'crm', icon: 'star', tone: 'danger' },
  contact_task_created: { kind: 'crm', icon: 'clock', tone: 'info' },
  contact_task_done: { kind: 'crm', icon: 'check', tone: 'success' },
  contact_merged: { kind: 'profile', icon: 'user', tone: 'info' },
  contact_merged_into: { kind: 'profile', icon: 'user', tone: 'neutral' },
  contact_merge_undone: { kind: 'profile', icon: 'refresh', tone: 'neutral' },
}
/** The icon and colour of a timeline entry; an entry of a type this build doesn't know yet still shows. */
export function timelineLook(type: string): TimelineLook {
  return LOOK[type as TimelineEvent['type']] ?? { kind: 'profile', icon: 'info', tone: 'neutral' }
}
export function knownTimelineType(type: string): boolean {
  return type in LOOK
}
const text = (v: unknown): string | null => (typeof v === 'string' && v ? v : null)

/** Where an entry leads: its chat or its order. */
export function timelineLink(event: TimelineEvent): { to: string; kind: 'chat' | 'order' } | null {
  const look = timelineLook(event.type)
  const conversation = text(event.data?.conversation_id)
  const order = text(event.data?.order_id)
  if ((look.kind === 'conversation' || look.kind === 'note') && conversation) return { to: `/inbox?c=${conversation}`, kind: 'chat' }
  if (look.kind === 'order' && order) return { to: `/orders/${order}`, kind: 'order' }
  return null
}
/** The profile fields an edit changed, as i18n-ready names (`name`, `email`, `language`, `attributes`), known ones only. */
export function changedFields(event: TimelineEvent): string[] {
  const fields = event.data?.fields
  if (!Array.isArray(fields)) return []
  const known = ['name', 'email', 'language', 'attributes']
  return [...new Set(fields.map((f) => (typeof f === 'string' && f.startsWith('attributes') ? 'attributes' : f)).filter((f): f is string => typeof f === 'string' && known.includes(f)))]
}
/** Events of two pages as one list, without repeats (a page can overlap the one before while entries arrive). */
export function mergeTimeline(have: readonly TimelineEvent[], more: readonly TimelineEvent[]): TimelineEvent[] {
  const seen = new Set(have.map((e) => `${e.type}:${e.id}`))
  return [...have, ...more.filter((e) => !seen.has(`${e.type}:${e.id}`))]
}

// ---- import (#55) -----------------------------------------------------------------------------------------------------

export const IMPORT_MAX_BYTES = 5 * 1024 * 1024
export type ImportFileProblem = 'missing' | 'tooLarge' | 'type' | 'empty'

export function importFileProblem(file: { name: string; size: number } | null): ImportFileProblem | null {
  if (!file) return 'missing'
  if (!/\.(csv|txt)$/i.test(file.name)) return 'type'
  if (file.size === 0) return 'empty'
  if (file.size > IMPORT_MAX_BYTES) return 'tooLarge'
  return null
}

export type MappedField = 'phone' | 'name' | 'email' | 'language'
export interface MappingRow {
  /** `phone`, `name`, `email`, `language`, or `attribute:<key>` */
  id: string
  field: MappedField | 'attribute'
  /** A custom field's label (its key when the schema no longer has it). */
  label: string | null
  /** The column of the file Trik read it from; null when the file has no such column. */
  header: string | null
}
/**
 * The mapping step: every Trik field with the file's column the server recognised for it (Arabic or English
 * headers), then the custom fields it found. The four built-in fields always show, so a missing one is visible.
 */
export function mappingRows(columns: ImportReport['columns'] | null | undefined, defs: readonly AttributeDefinition[] = []): MappingRow[] {
  const fields: MappedField[] = ['phone', 'name', 'email', 'language']
  const rows: MappingRow[] = fields.map((f) => ({ id: f, field: f, label: null, header: columns?.[f] ?? null }))
  for (const [key, header] of Object.entries(columns?.attributes ?? {})) {
    rows.push({ id: `attribute:${key}`, field: 'attribute', label: defs.find((d) => d.key === key)?.label ?? key, header })
  }
  return rows
}
export function ignoredColumns(columns: ImportReport['columns'] | null | undefined): string[] {
  return (columns?.ignored ?? []).filter((c) => typeof c === 'string' && c.trim() !== '')
}
/**
 * The refused rows as a CSV to fix and send again. A cell that a spreadsheet would run as a formula gets a leading
 * apostrophe; a phone number keeps its plus.
 */
export function refusedRowsCsv(errors: ImportReport['errors'], head: { line: string; column: string; value: string; reason: string }, reason: (code: string) => string): string {
  const cell = (v: string | number) => {
    const text = String(v)
    const safe = /^[\s\u200b-\u200f\u202a-\u202e\u2066-\u2069\ufeff]*[=@-]/.test(text) || /^[\t\r\n]/.test(text) || /^\+(?![\d\s().-]+$)/.test(text) ? `'${text}` : text
    return /[",;\t\n\r]/.test(safe) ? `"${safe.replaceAll('"', '""')}"` : safe
  }
  const rows = [[head.line, head.column, head.value, head.reason], ...errors.map((e) => [e.line, e.column ?? '', e.value ?? '', reason(e.reason)])]
  return `\uFEFF${rows.map((r) => r.map(cell).join(',')).join('\r\n')}\r\n`
}
/** May the checked file be imported? Not when nothing in it is valid. */
export function canRunImport(report: ImportReport | null): boolean {
  return !!report && report.dry_run && report.valid > 0
}
/** What the wizard's options send: overwrite only for someone who may edit contacts, consent only with its attestation. */
export function importOptions(
  form: { overwrite: boolean; consent: boolean; attested: boolean },
  may: { update: boolean; consent: boolean },
): { overwrite: boolean; marketing_consent: boolean; attested: boolean; problem: 'attest' | null } {
  const consent = may.consent && form.consent
  return { overwrite: may.update && form.overwrite, marketing_consent: consent, attested: consent && form.attested, problem: consent && !form.attested ? 'attest' : null }
}
export function importTone(status: ImportReport['status']): BadgeTone {
  return status === 'done' ? 'success' : status === 'failed' ? 'danger' : status === 'preview' ? 'neutral' : 'info'
}
export const importActive = (status: ImportReport['status']): boolean => status === 'queued' || status === 'running'

// ---- export (#78) -----------------------------------------------------------------------------------------------------

export function exportTone(status: ContactExport['status']): BadgeTone {
  return status === 'ready' ? 'success' : status === 'failed' ? 'danger' : status === 'expired' ? 'neutral' : 'info'
}
export const exportActive = (status: ContactExport['status']): boolean => status === 'queued' || status === 'running'
/** "13.0 MB", "412 KB": the number and the unit apart, for the page to format and translate. */
export function fileSize(bytes: number | null | undefined): { value: number; unit: 'kb' | 'mb' } | null {
  if (bytes === null || bytes === undefined) return null
  return bytes >= 1024 * 1024 ? { value: Math.round((bytes / (1024 * 1024)) * 10) / 10, unit: 'mb' } : { value: Math.max(1, Math.round(bytes / 1024)), unit: 'kb' }
}
