/**
 * The segment rule builder (W13; #75, #124): which rules exist, the draft the page edits, and its way to and from the
 * API's definition. The API checks everything again (Modules\Contacts\Domain\SegmentDefinition). Pure, tested in
 * tests/unit/segments.spec.ts.
 */
import type { InjectionKey } from 'vue'
import type { components } from '~/types/api'
import type { AttributeDefinition } from '../../contacts/utils/customers'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'
import { toWesternDigits } from '../../ui/utils/format'

export type Segment = components['schemas']['Segment']
export type SegmentDefinition = components['schemas']['SegmentDefinition']

export const MAX_RULES = 30
export const MAX_LEVELS = 3
export const MAX_SEGMENTS = 100
const MAX_DAYS = 3650
const MAX_MONEY = 100_000_000_000

export type ValueKind = 'text' | 'language' | 'days' | 'bool' | 'tag' | 'tiers' | 'flag' | 'consent' | 'count' | 'money' | 'product' | 'governorates' | 'attribute'
export type FieldGroup = 'customer' | 'orders' | 'messaging'
const COMPARE = ['gte', 'lte', 'eq', 'neq', 'gt', 'lt'] as const

export interface FieldSpec { field: string; group: FieldGroup; ops: readonly string[]; kind: ValueKind }
/** The fields in the order "Add a rule about" lists them. The first operator is the one a new rule starts with. */
export const FIELDS: readonly FieldSpec[] = [
  { field: 'name', group: 'customer', ops: ['contains', 'not_contains', 'exists', 'not_exists'], kind: 'text' },
  { field: 'email', group: 'customer', ops: ['exists', 'not_exists', 'contains', 'not_contains'], kind: 'text' },
  { field: 'language', group: 'customer', ops: ['eq', 'neq', 'exists', 'not_exists'], kind: 'language' },
  { field: 'created', group: 'customer', ops: ['within_days', 'before_days'], kind: 'days' },
  { field: 'tag', group: 'customer', ops: ['has', 'not_has'], kind: 'tag' },
  { field: 'tier', group: 'customer', ops: ['in', 'not_in'], kind: 'tiers' },
  { field: 'flag', group: 'customer', ops: ['has', 'not_has'], kind: 'flag' },
  { field: 'blocked', group: 'customer', ops: ['is'], kind: 'bool' },
  { field: 'orders.count', group: 'orders', ops: COMPARE, kind: 'count' },
  { field: 'orders.delivered_count', group: 'orders', ops: COMPARE, kind: 'count' },
  { field: 'orders.total_value', group: 'orders', ops: COMPARE, kind: 'money' },
  { field: 'orders.delivered_value', group: 'orders', ops: COMPARE, kind: 'money' },
  { field: 'orders.last_order', group: 'orders', ops: ['before_days', 'within_days'], kind: 'days' },
  { field: 'orders.product', group: 'orders', ops: ['bought', 'not_bought'], kind: 'product' },
  { field: 'orders.governorate', group: 'orders', ops: ['in', 'not_in'], kind: 'governorates' },
  { field: 'cart.abandoned', group: 'orders', ops: ['within_days'], kind: 'days' },
  { field: 'consent.marketing', group: 'messaging', ops: ['is', 'is_not'], kind: 'consent' },
  { field: 'consent.utility', group: 'messaging', ops: ['is', 'is_not'], kind: 'consent' },
  { field: 'engagement.last_message', group: 'messaging', ops: ['within_days', 'before_days', 'never'], kind: 'days' },
]
const BY_FIELD = new Map(FIELDS.map((f) => [f.field, f]))
export const ATTRIBUTE = 'attribute.'
const VALUELESS = ['exists', 'not_exists', 'never']
export const needsValue = (op: string): boolean => !VALUELESS.includes(op)

/** A field's key for i18n: dots are paths there. */
export const fieldKey = (field: string): string => field.replace('.', '_')
export const attributeOf = (field: string, defs: readonly AttributeDefinition[]): AttributeDefinition | null => (field.startsWith(ATTRIBUTE) ? defs.find((d) => d.key === field.slice(ATTRIBUTE.length)) ?? null : null)
export const kindOf = (field: string): ValueKind | null => (field.startsWith(ATTRIBUTE) ? 'attribute' : BY_FIELD.get(field)?.kind ?? null)

/** The operators a field takes; a custom field's depend on its type (comparing sizes only makes sense for numbers and dates). */
export function opsFor(field: string, defs: readonly AttributeDefinition[] = []): readonly string[] {
  if (!field.startsWith(ATTRIBUTE)) return BY_FIELD.get(field)?.ops ?? []
  const type = attributeOf(field, defs)?.type
  if (type === 'number' || type === 'date') return ['eq', 'neq', 'gte', 'lte', 'gt', 'lt', 'exists', 'not_exists']
  return type === 'select' ? ['eq', 'neq', 'exists', 'not_exists'] : ['eq', 'neq', 'contains', 'exists', 'not_exists']
}

// ---- the draft ----------------------------------------------------------------------------------------------------------

/** One condition as the form holds it: `value` is typed text, `list` the ticked ones of a multiple choice. */
export interface DraftRule { id: string; field: string; op: string; value: string; list: string[] }
export interface DraftGroup { id: string; match: 'all' | 'any'; rules: DraftNode[] }
export type DraftNode = DraftRule | DraftGroup
export const isGroup = (n: DraftNode): n is DraftGroup => 'rules' in n

let made = 0
const nextId = () => `n${++made}`

export function newRule(field: string, defs: readonly AttributeDefinition[] = []): DraftRule {
  const kind = kindOf(field)
  const value = kind === 'bool' ? 'false' : kind === 'consent' ? 'granted' : kind === 'flag' ? 'refusals' : kind === 'language' ? 'ar' : ''
  return { id: nextId(), field, op: opsFor(field, defs)[0] ?? '', value, list: [] }
}
export const newGroup = (match: 'all' | 'any' = 'any', rules: DraftNode[] = []): DraftGroup => ({ id: nextId(), match, rules })

/** The rule on another field: its operator and value start over. */
export const withField = (rule: DraftRule, field: string, defs: readonly AttributeDefinition[]): DraftRule => (field === rule.field ? rule : { ...newRule(field, defs), id: rule.id })

/** Every condition of a draft, depth first. */
export const rulesOf = (g: DraftGroup): DraftRule[] => g.rules.flatMap((n) => (isGroup(n) ? rulesOf(n) : [n]))
/** How many levels of groups a draft has (the top one counts). */
export const levelsOf = (g: DraftGroup): number => 1 + Math.max(0, ...g.rules.filter(isGroup).map(levelsOf))

/** The draft with one node changed by `change` (null takes it out). Groups on the way are copied, the rest is shared. */
export function editNode(group: DraftGroup, id: string, change: (node: DraftNode) => DraftNode | null): DraftGroup {
  if (group.id === id) return (change(group) as DraftGroup | null) ?? group
  let touched = false
  const rules = group.rules.flatMap((n): DraftNode[] => {
    if (n.id === id) {
      touched = true
      const next = change(n)
      return next ? [next] : []
    }
    if (!isGroup(n)) return [n]
    const next = editNode(n, id, change)
    if (next !== n) touched = true
    return [next]
  })
  return touched ? { ...group, rules } : group
}
export const addTo = (group: DraftGroup, id: string, node: DraftNode): DraftGroup => editNode(group, id, (g) => (isGroup(g) ? { ...g, rules: [...g.rules, node] } : g))

// ---- the API's definition -------------------------------------------------------------------------------------------------

const isObject = (v: unknown): v is Record<string, unknown> => !!v && typeof v === 'object' && !Array.isArray(v)

/** A saved definition as a draft. A rule this build does not know shows as unknown and stops saving, so it is never dropped in silence. */
export function fromDefinition(def: unknown, currency = 'EGP'): DraftGroup {
  const g = isObject(def) ? def : {}
  const rules = (Array.isArray(g.rules) ? g.rules : []).filter(isObject).map((r): DraftNode => {
    if ('rules' in r) return fromDefinition(r, currency)
    const field = String(r.field ?? '')
    const v = r.value
    const list = Array.isArray(v) ? v.map(String) : []
    const value = Array.isArray(v) || v === undefined || v === null ? '' : kindOf(field) === 'money' && typeof v === 'number' ? minorUnitsToInput(v, currency) : String(v)
    return { id: nextId(), field, op: String(r.op ?? ''), value, list }
  })
  return { id: nextId(), match: g.match === 'any' ? 'any' : 'all', rules }
}

export type RuleProblem = 'required' | 'tooLong' | 'number' | 'days' | 'money' | 'date' | 'unknown' | 'emptyGroup'

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/
/** A rule's value as the API takes it, or what is wrong with it. */
export function ruleValue(rule: DraftRule, defs: readonly AttributeDefinition[] = [], currency = 'EGP'): { value?: unknown } | { problem: RuleProblem } {
  const kind = kindOf(rule.field)
  // a custom field that was removed since is refused by the API too
  if (!kind || !rule.op || (kind === 'attribute' && !attributeOf(rule.field, defs))) return { problem: 'unknown' }
  if (!needsValue(rule.op)) return {}
  const text = rule.value.trim()
  const digits = toWesternDigits(text)
  if (kind === 'tiers' || kind === 'governorates') return rule.list.length ? { value: [...rule.list] } : { problem: 'required' }
  if (!text) return { problem: 'required' }
  switch (kind) {
    case 'bool': return { value: text === 'true' }
    case 'days': return /^\d+$/.test(digits) && +digits >= 1 && +digits <= MAX_DAYS ? { value: +digits } : { problem: 'days' }
    case 'count': return /^\d+$/.test(digits) && +digits <= 100_000 ? { value: +digits } : { problem: 'number' }
    case 'money': {
      const amount = parseMinorUnits(text, MAX_MONEY, currency)
      return typeof amount === 'number' ? { value: amount } : { problem: 'money' }
    }
    case 'tag': return UUID.test(text) ? { value: text } : { problem: 'required' }
    case 'text': return [...text].length <= 100 ? { value: text } : { problem: 'tooLong' }
    case 'product': return [...text].length <= 255 ? { value: text } : { problem: 'tooLong' }
    case 'attribute': {
      const type = attributeOf(rule.field, defs)?.type
      if (type === 'number') return /^-?\d+([.,]\d+)?$/.test(digits) ? { value: Number(digits.replace(',', '.')) } : { problem: 'number' }
      if (type === 'date') return /^\d{4}-\d{2}-\d{2}$/.test(digits) ? { value: digits } : { problem: 'date' }
      return [...text].length <= 200 ? { value: text } : { problem: 'tooLong' }
    }
    default: return { value: text }
  }
}

/** What stops the draft from being counted or saved, by node id. An empty object: it is ready. */
export function draftProblems(group: DraftGroup, defs: readonly AttributeDefinition[] = [], currency = 'EGP', top = true): Record<string, RuleProblem> {
  const out: Record<string, RuleProblem> = {}
  if (!top && !group.rules.length) out[group.id] = 'emptyGroup'
  for (const n of group.rules) {
    if (isGroup(n)) Object.assign(out, draftProblems(n, defs, currency, false))
    else {
      const v = ruleValue(n, defs, currency)
      if ('problem' in v) out[n.id] = v.problem
    }
  }
  return out
}

/** The draft as the API takes it (call it on a draft without problems). */
export function toDefinition(group: DraftGroup, defs: readonly AttributeDefinition[] = [], currency = 'EGP'): SegmentDefinition {
  return {
    match: group.match,
    rules: group.rules.map((n) => {
      if (isGroup(n)) return toDefinition(n, defs, currency)
      const v = ruleValue(n, defs, currency)
      return { field: n.field, op: n.op, ...('value' in v ? { value: v.value } : {}) }
    }) as SegmentDefinition['rules'],
  }
}

/** The same definition however its keys are ordered and its lists sorted (jsonb keeps neither). */
export function definitionKey(def: unknown): string {
  const g = isObject(def) ? def : {}
  if (!('rules' in g)) return JSON.stringify([g.field, g.op, Array.isArray(g.value) ? [...g.value].map(String).sort() : g.value ?? null])
  return JSON.stringify([g.match === 'any' ? 'any' : 'all', (g.rules as unknown[] ?? []).map(definitionKey)])
}

// ---- what the page hands the nested rules -------------------------------------------------------------------------------

export interface SegmentEditor {
  readonly readonly: boolean
  readonly full: boolean
  readonly problems: Record<string, RuleProblem>
  readonly attributes: readonly AttributeDefinition[]
  setMatch: (id: string, match: 'all' | 'any') => void
  change: (id: string, patch: Partial<DraftRule>) => void
  setField: (id: string, field: string) => void
  remove: (id: string) => void
  addRule: (groupId: string, field?: string) => void
  addGroup: (groupId: string) => void
}
export const SEGMENT_EDITOR: InjectionKey<SegmentEditor> = Symbol('segment-editor')
