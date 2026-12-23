/**
 * Pure logic of the Automations screens (W40 builder, W41 list and recipes, W42 runs, test and versions), tested in
 * tests/unit/automations.spec.ts. API: packages/contracts/openapi/trik.v1.yaml, tag Automations; the rules are
 * apps/api/modules/Automations (Domain\Definition, Domain\Condition).
 *
 * The builder edits a definition exactly as the API stores it: a trigger, entry conditions, and a flat list of
 * steps. A step goes on to the next in the list unless it names a `next` (a branch: `then` / `else`); `null` ends
 * the run. Every function here returns a new value and never changes its argument.
 */
import type { components } from '~/types/api'
import type { IconName } from '../../ui/utils/icons'
import type { ChipTone } from '../../ui/utils/kit'
import { intlLocale } from '../../ui/utils/format'

export type Automation = components['schemas']['Automation']
export type AutomationDetail = components['schemas']['AutomationDetail']
export type AutomationStatus = components['schemas']['AutomationStatus']
export type Definition = components['schemas']['AutomationDefinition']
export type Step = components['schemas']['AutomationStep']
export type StepType = Step['type']
export type Trigger = NonNullable<Definition['trigger']>
export type TriggerType = components['schemas']['AutomationTrigger']
export type Condition = components['schemas']['AutomationCondition']
export type Recipe = components['schemas']['AutomationRecipe']
export type Version = components['schemas']['AutomationVersion']
export type Run = components['schemas']['AutomationRun']
export type RunStatus = components['schemas']['AutomationRunStatus']
export type RunStep = components['schemas']['AutomationRunStep']
export type TestRun = components['schemas']['AutomationTestRun']
export type Stats = components['schemas']['AutomationStats']
export interface SummaryRow { automation_id: string; runs: number; completed: number; failed: number; messages: number; cost_micros: number }

// ---------------------------------------------------------------------------------------------------------------
// What the API accepts
// ---------------------------------------------------------------------------------------------------------------
export const LIMITS = { steps: 50, conditions: 10, keywords: 30, keyword: 100, text: 1024, params: 10, param: 200, note: 500, noteText: 1000, value: 500, name: 120, description: 500, waitMin: 1, waitMax: 129_600, cooldownMax: 43_200, priorityMax: 1000 } as const

export const AUTOMATION_STATUSES: readonly AutomationStatus[] = ['draft', 'active', 'paused', 'archived']
export const isAutomationStatus = (v: unknown): v is AutomationStatus => typeof v === 'string' && (AUTOMATION_STATUSES as readonly string[]).includes(v)
/** The chip of a state. "Live" is green, never lime (lime is the Trik'd chip only). */
export const automationTone = (status: AutomationStatus): ChipTone => (({ draft: 'mute', active: 'ok', paused: 'warn', archived: 'out' }) as const)[status]

export const RUN_STATUSES: readonly RunStatus[] = ['running', 'waiting', 'completed', 'exited', 'failed']
export const isRunStatus = (v: unknown): v is RunStatus => typeof v === 'string' && (RUN_STATUSES as readonly string[]).includes(v)
export const runTone = (status: RunStatus): ChipTone => (({ running: 'info', waiting: 'warn', completed: 'ok', exited: 'mute', failed: 'bad' }) as const)[status]

/** Triggers, in the order the picker lists them, by group. */
export const TRIGGER_GROUPS: readonly { group: 'messages' | 'orders' | 'delivery' | 'customers'; types: readonly TriggerType[] }[] = [
  { group: 'messages', types: ['keyword', 'button_reply', 'message_received', 'campaign_reply'] },
  { group: 'orders', types: ['order_created', 'order_confirmed', 'order_cancelled', 'cart_abandoned'] },
  { group: 'delivery', types: ['order_shipped', 'order_out_for_delivery', 'order_delivery_failed', 'order_delivered', 'order_refused'] },
  { group: 'customers', types: ['contact_tagged', 'customer_inactive'] },
]
export const TRIGGER_TYPES: readonly TriggerType[] = TRIGGER_GROUPS.flatMap((g) => g.types)
export const isTriggerType = (v: unknown): v is TriggerType => typeof v === 'string' && (TRIGGER_TYPES as readonly string[]).includes(v)
const TRIGGER_ICONS: Record<TriggerType, IconName> = {
  keyword: 'chat', button_reply: 'chat', message_received: 'inbox', campaign_reply: 'megaphone', order_created: 'orders', order_confirmed: 'confirm', order_cancelled: 'ban',
  cart_abandoned: 'box', order_shipped: 'truck', order_out_for_delivery: 'truck', order_delivery_failed: 'alert', order_delivered: 'checkCircle', order_refused: 'undo',
  contact_tagged: 'tag', customer_inactive: 'clock',
}
export const triggerIcon = (type: string | null | undefined): IconName => (isTriggerType(type) ? TRIGGER_ICONS[type] : 'bolt')
/** Triggers that carry an order (the test run can take one). */
export const triggerHasOrder = (type: string | null | undefined) => typeof type === 'string' && type.startsWith('order_')

/** A new trigger of a type, with the API's defaults written out so the form shows them. */
export function blankTrigger(type: TriggerType): Trigger {
  switch (type) {
    case 'keyword': return { type, keywords: [], match: 'word' }
    case 'button_reply': return { type, reply_ids: [] }
    case 'message_received': return { type, new_conversation_only: false }
    case 'campaign_reply': return { type, within_hours: 72 }
    case 'cart_abandoned': return { type, after_minutes: 60 }
    case 'customer_inactive': return { type, days: 60 }
    default: return { type }
  }
}

export const STEP_TYPES: readonly StepType[] = ['send_template', 'send_text', 'wait', 'branch', 'tag', 'assign', 'handoff', 'set_field', 'create_note', 'webhook', 'stop']
export const isStepType = (v: unknown): v is StepType => typeof v === 'string' && (STEP_TYPES as readonly string[]).includes(v)
/** The icon and the tint of a step's tile (the tint says what kind of thing it does, as in the drawing). */
export const STEP_LOOK: Record<StepType, { icon: IconName; tone: 'ok' | 'info' | 'warn' | 'bad' | 'mute' }> = {
  send_template: { icon: 'chat', tone: 'ok' }, send_text: { icon: 'send', tone: 'ok' }, wait: { icon: 'clock', tone: 'info' }, branch: { icon: 'rules', tone: 'warn' },
  tag: { icon: 'tag', tone: 'info' }, assign: { icon: 'user', tone: 'info' }, handoff: { icon: 'users', tone: 'info' }, set_field: { icon: 'edit', tone: 'info' },
  create_note: { icon: 'note', tone: 'mute' }, webhook: { icon: 'link', tone: 'mute' }, stop: { icon: 'ban', tone: 'bad' },
}
/** `stop` and `handoff` end the run: nothing comes after them. */
export const endsRun = (type: StepType) => type === 'stop' || type === 'handoff'
/** What the person who publishes must be allowed to do for this step (the publisher's ceiling), or null. */
export function stepPermission(type: StepType): string | null {
  if (type === 'tag' || type === 'create_note') return 'inbox.conversations.reply'
  if (type === 'assign' || type === 'handoff') return 'inbox.conversations.assign'
  if (type === 'set_field') return 'contacts.contacts.update'
  return null
}

/** The `{{variables}}` a text or a template parameter may hold. Any other is refused by the API. */
export const VARIABLES = ['contact.name', 'contact.first_name', 'order.number', 'order.total', 'order.status', 'order.tracking_url', 'order.tracking_number', 'order.courier', 'cart.url', 'cart.total', 'keyword'] as const
/** The `{{…}}` in a text the API would refuse. */
export function unknownVariables(text: string): string[] {
  const found = [...text.matchAll(/\{\{\s*([^}]*?)\s*\}\}/g)].map((m) => m[1] ?? '')
  return [...new Set(found.filter((v) => !(VARIABLES as readonly string[]).includes(v)))]
}

// ---------------------------------------------------------------------------------------------------------------
// Conditions
// ---------------------------------------------------------------------------------------------------------------
export type ConditionKind = 'language' | 'tag' | 'tier' | 'int' | 'money' | 'bool' | 'status' | 'payment' | 'text' | 'attribute'
export type ConditionOp = Condition['op']
export const CONDITION_FIELDS: readonly { field: string; ops: readonly ConditionOp[]; kind: ConditionKind }[] = [
  { field: 'contact.language', ops: ['eq', 'neq'], kind: 'language' },
  { field: 'contact.tag', ops: ['has', 'not_has'], kind: 'tag' },
  { field: 'contact.tier', ops: ['eq', 'neq'], kind: 'tier' },
  { field: 'contact.orders', ops: ['eq', 'gte', 'lte'], kind: 'int' },
  { field: 'contact.marketing_consent', ops: ['is'], kind: 'bool' },
  { field: 'contact.attribute', ops: ['eq', 'neq', 'contains', 'exists', 'not_exists'], kind: 'attribute' },
  { field: 'order.status', ops: ['eq', 'neq', 'in'], kind: 'status' },
  { field: 'order.total', ops: ['gte', 'lte'], kind: 'money' },
  { field: 'order.payment', ops: ['eq', 'neq'], kind: 'payment' },
  { field: 'conversation.window_open', ops: ['is'], kind: 'bool' },
  { field: 'time.business_hours', ops: ['is'], kind: 'bool' },
  { field: 'message.reply_id', ops: ['eq', 'neq', 'in'], kind: 'text' },
]
export const ORDER_STATUSES = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned', 'cancelled'] as const
export const TIERS = ['new', 'regular', 'vip'] as const

/** `contact.attribute.size` → `contact.attribute` (the row of CONDITION_FIELDS) and its key. */
export function conditionField(field: string): { base: string; key: string } {
  return field.startsWith('contact.attribute.') ? { base: 'contact.attribute', key: field.slice('contact.attribute.'.length) } : { base: field, key: '' }
}
export const conditionSpec = (field: string) => CONDITION_FIELDS.find((f) => f.field === conditionField(field).base)
/** A condition the form can edit (a field and an op it knows). Others (a segment) are shown as they are and kept. */
export const conditionEditable = (c: Condition) => !!conditionSpec(c.field)?.ops.includes(c.op)

/** A new condition on a field, with its first op and a value of the right kind. */
export function blankCondition(base = 'contact.language'): Condition {
  const spec = CONDITION_FIELDS.find((f) => f.field === base) ?? CONDITION_FIELDS[0]!
  const op = spec.ops[0]!
  return withConditionOp({ field: spec.kind === 'attribute' ? 'contact.attribute.' : spec.field, op, value: defaultValue(spec.kind) }, op)
}
function defaultValue(kind: ConditionKind): unknown {
  return ({ language: 'ar', tag: '', tier: 'vip', int: 1, money: 0, bool: true, status: 'confirmed', payment: 'cod', text: '', attribute: '' } as const)[kind]
}
/** Changes the op and reshapes the value with it: `in` takes a list, `exists` takes none. */
export function withConditionOp(c: Condition, op: ConditionOp): Condition {
  if (op === 'exists' || op === 'not_exists') return { field: c.field, op }
  if (op === 'in') return { ...c, op, value: Array.isArray(c.value) ? c.value : c.value === undefined || c.value === '' ? [] : [c.value] }
  const kind = conditionSpec(c.field)?.kind ?? 'text'
  const value = Array.isArray(c.value) ? c.value[0] ?? defaultValue(kind) : c.value ?? defaultValue(kind)
  return { ...c, op, value }
}

// ---------------------------------------------------------------------------------------------------------------
// The step list
// ---------------------------------------------------------------------------------------------------------------
/** An id for a new step: the type's short name and the first free number (`wait-2`). Ids are 1 to 32 of a-z 0-9 _ -. */
export function newStepId(steps: readonly Step[], type: StepType): string {
  const base = ({ send_template: 'template', send_text: 'text', wait: 'wait', branch: 'if', tag: 'tag', assign: 'assign', handoff: 'handoff', set_field: 'field', create_note: 'note', webhook: 'webhook', stop: 'stop' } as const)[type]
  const taken = new Set(steps.map((s) => s.id))
  for (let n = 1; ; n++) {
    const id = n === 1 ? base : `${base}-${n}`
    if (!taken.has(id)) return id
  }
}

/** A new step of a type, with the fields its form edits. */
export function blankStep(type: StepType, id: string): Step {
  switch (type) {
    case 'send_text': return { id, type, text: { ar: '', en: '' } }
    case 'send_template': return { id, type, template: { name: '', language: 'ar', params: [] } }
    case 'wait': return { id, type, minutes: 60 }
    case 'branch': return { id, type, condition: blankCondition(), then: null, else: null }
    case 'tag': return { id, type, tag_id: '', action: 'add' }
    case 'set_field': return { id, type, key: '', value: '' }
    case 'create_note': return { id, type, text: '' }
    case 'webhook': return { id, type, url: '' }
    default: return { id, type }
  }
}

export const canAddStep = (steps: readonly Step[]) => steps.length < LIMITS.steps

/** Puts a step at `index` (0 = first; past the end = last). */
export function insertStep(steps: readonly Step[], index: number, step: Step): Step[] {
  const at = Math.max(0, Math.min(index, steps.length))
  return [...steps.slice(0, at), step, ...steps.slice(at)]
}

/** Moves a step one place up (-1) or down (1). At the edge, or for an unknown id, the same list comes back. */
export function moveStep(steps: readonly Step[], id: string, by: -1 | 1): Step[] {
  const from = steps.findIndex((s) => s.id === id)
  const to = from + by
  if (from < 0 || to < 0 || to >= steps.length) return steps as Step[]
  const out = [...steps]
  ;[out[from], out[to]] = [out[to]!, out[from]!]
  return out
}

/**
 * Takes a step out. Steps that named it stop naming it: a `next` goes back to "the next in the list", a branch's
 * `then` / `else` ends the run there (the API refuses a reference to a step that is gone).
 */
export function removeStep(steps: readonly Step[], id: string): Step[] {
  return steps.filter((s) => s.id !== id).map((s) => {
    if (s.next !== id && s.then !== id && s.else !== id) return s
    const out: Step = { ...s }
    if (out.next === id) delete out.next
    if (out.then === id) out.then = null
    if (out.else === id) out.else = null
    return out
  })
}

/** A copy of a step right after it, with a new id; the copy follows the list (it keeps no `next`). */
export function duplicateStep(steps: readonly Step[], id: string): { steps: Step[]; id: string | null } {
  const index = steps.findIndex((s) => s.id === id)
  const source = steps[index]
  if (!source || !canAddStep(steps)) return { steps: steps as Step[], id: null }
  const copy: Step = { ...structuredClone(source), id: newStepId(steps, source.type) }
  delete copy.next
  return { steps: insertStep(steps, index + 1, copy), id: copy.id }
}

/** Replaces one step (found by id). */
export const replaceStep = (steps: readonly Step[], step: Step): Step[] => steps.map((s) => (s.id === step.id ? step : s))

/** Where a run goes after a step that is not a branch: the next in the list, a named step, or the end. */
export function stepFlow(steps: readonly Step[], index: number): { kind: 'next' | 'jump' | 'end'; to: string | null } {
  const step = steps[index]
  if (!step || endsRun(step.type)) return { kind: 'end', to: null }
  if (step.next === null) return { kind: 'end', to: null }
  if (typeof step.next === 'string') return steps[index + 1]?.id === step.next ? { kind: 'next', to: step.next } : { kind: 'jump', to: step.next }
  const following = steps[index + 1]
  return following ? { kind: 'next', to: following.id } : { kind: 'end', to: null }
}

/** The `next` to store for a choice in the "Then" select: '' = the next in the list, 'end' = stop here, else a step id. */
export function withNext(step: Step, choice: string): Step {
  const out: Step = { ...step }
  if (choice === '') delete out.next
  else out.next = choice === 'end' ? null : choice
  return out
}
export const nextChoice = (step: Step): string => (step.next === null ? 'end' : typeof step.next === 'string' ? step.next : '')

/** Steps no path from the first step reaches (the API refuses to publish them). */
export function unreachableSteps(steps: readonly Step[]): string[] {
  if (!steps.length) return []
  const index = new Map(steps.map((s, i) => [s.id, i]))
  const seen = new Set<string>()
  const todo = [steps[0]!.id]
  while (todo.length) {
    const id = todo.pop()!
    const i = index.get(id)
    if (i === undefined || seen.has(id)) continue
    seen.add(id)
    const step = steps[i]!
    if (step.type === 'branch') {
      for (const to of [step.then, step.else]) if (typeof to === 'string') todo.push(to)
    } else {
      const flow = stepFlow(steps, i)
      if (flow.to) todo.push(flow.to)
    }
  }
  return steps.filter((s) => !seen.has(s.id)).map((s) => s.id)
}

// ---------------------------------------------------------------------------------------------------------------
// Waits and other formatting
// ---------------------------------------------------------------------------------------------------------------
export type WaitUnit = 'minutes' | 'hours' | 'days'
const UNIT_MINUTES: Record<WaitUnit, number> = { minutes: 1, hours: 60, days: 1440 }
/** 1440 → 1 day; 90 → 90 minutes (the largest unit that divides it). */
export function splitWait(minutes: number | null | undefined): { amount: number; unit: WaitUnit } {
  const m = typeof minutes === 'number' && Number.isFinite(minutes) && minutes > 0 ? Math.round(minutes) : 0
  if (m > 0 && m % 1440 === 0) return { amount: m / 1440, unit: 'days' }
  if (m > 0 && m % 60 === 0) return { amount: m / 60, unit: 'hours' }
  return { amount: m, unit: 'minutes' }
}
/** Back to minutes, kept inside what the API takes (`min` to `max`). */
export function joinWait(amount: number, unit: WaitUnit, min: number = LIMITS.waitMin, max: number = LIMITS.waitMax): number {
  const m = Math.round((Number.isFinite(amount) ? amount : 0) * UNIT_MINUTES[unit])
  return Math.max(min, Math.min(max, m))
}

/** Digits typed in a number field → an integer in a range, or null when it is not a number. */
export function parseCount(text: string, min: number, max: number): number | null {
  const t = text.trim()
  if (!/^\d{1,9}$/.test(t)) return null
  return Math.max(min, Math.min(max, Number(t)))
}

/** USD micros as text: "USD 6.05", and four decimals under a dollar ("USD 0.0036": one message's price). */
export function usd(micros: number | null | undefined, locale: string): string {
  const n = (micros ?? 0) / 1_000_000
  const digits = n !== 0 && Math.abs(n) < 1 ? 4 : 2
  return new Intl.NumberFormat(intlLocale(locale), { style: 'currency', currency: 'USD', currencyDisplay: 'code', minimumFractionDigits: digits, maximumFractionDigits: digits }).format(n)
}

/** The text of a step in the reader's language, falling back to the other one. */
export function stepText(step: Step, locale: string): string {
  const t = step.text
  if (typeof t === 'string') return t
  if (!t) return ''
  const first = locale === 'ar' ? t.ar : t.en
  return (first?.trim() ? first : (locale === 'ar' ? t.en : t.ar)) ?? ''
}

/** One line, cut to `max` characters with an ellipsis. */
export function excerpt(text: string, max = 80): string {
  const line = text.replace(/\s+/g, ' ').trim()
  const chars = [...line]
  return chars.length > max ? `${chars.slice(0, max - 1).join('')}…` : line
}

// ---------------------------------------------------------------------------------------------------------------
// Saving
// ---------------------------------------------------------------------------------------------------------------
const blank = (v: unknown) => v === undefined || v === null || (typeof v === 'string' && v.trim() === '')

/**
 * The definition as the API takes it: fields the form left empty are dropped (an empty number means "the
 * conversation's number", an empty language of a text is not sent), keywords are trimmed and de-duplicated.
 * Nothing the seller typed is changed otherwise: a draft may be incomplete.
 */
export function cleanDefinition(def: Definition): Definition {
  const out: Definition = {}
  if (def.trigger) {
    const t: Trigger = { ...def.trigger }
    if (t.keywords) t.keywords = [...new Set(t.keywords.map((k) => k.trim()).filter(Boolean))]
    if (t.reply_ids) {
      t.reply_ids = [...new Set(t.reply_ids.map((k) => k.trim()).filter(Boolean))]
      if (!t.reply_ids.length) delete t.reply_ids
    }
    if (blank(t.tag_id)) delete t.tag_id
    out.trigger = t
  }
  if (def.conditions?.length) out.conditions = def.conditions.map(cleanCondition)
  if (def.exit && def.exit.on_order !== undefined) out.exit = { on_order: def.exit.on_order }
  if (def.settings && Object.keys(def.settings).length) out.settings = { ...def.settings }
  out.steps = (def.steps ?? []).map(cleanStep)
  return out
}
function cleanCondition(c: Condition): Condition {
  if (c.op === 'exists' || c.op === 'not_exists') return { field: c.field, op: c.op }
  return { field: c.field, op: c.op, value: typeof c.value === 'string' ? c.value.trim() : c.value }
}
function cleanStep(step: Step): Step {
  const s: Step = { ...step }
  for (const key of ['number_id', 'user_id', 'team_id', 'note'] as const) if (blank(s[key])) delete s[key]
  if (s.type === 'send_text' && s.text && typeof s.text === 'object') {
    const text: { ar?: string; en?: string } = {}
    if (!blank(s.text.ar)) text.ar = s.text.ar
    if (!blank(s.text.en)) text.en = s.text.en
    s.text = text
  }
  if (s.type === 'send_template' && s.template) s.template = { ...s.template, params: [...(s.template.params ?? [])] }
  if (s.type === 'branch' && s.condition) s.condition = cleanCondition(s.condition)
  if (s.type === 'webhook' && typeof s.url === 'string') s.url = s.url.trim()
  return s
}

/** Do two definitions say the same thing? (Key order does not count: the database returns its own.) */
export function sameDefinition(a: unknown, b: unknown): boolean {
  return stable(a) === stable(b)
}
function stable(v: unknown): string {
  if (Array.isArray(v)) return `[${v.map(stable).join(',')}]`
  if (v && typeof v === 'object') return `{${Object.keys(v).sort().filter((k) => (v as Record<string, unknown>)[k] !== undefined).map((k) => `${JSON.stringify(k)}:${stable((v as Record<string, unknown>)[k])}`).join(',')}}`
  return JSON.stringify(v) ?? 'null'
}

/** What stops "Publish" before the API is asked: the two things every automation needs. */
export function publishBlockers(def: Definition): ('trigger' | 'steps')[] {
  const out: ('trigger' | 'steps')[] = []
  if (!def.trigger?.type) out.push('trigger')
  if (!def.steps?.length) out.push('steps')
  return out
}

// ---------------------------------------------------------------------------------------------------------------
// Validation errors (422 `validation-failed` on save, `definition-invalid` on publish: `errors` by path)
// ---------------------------------------------------------------------------------------------------------------
export interface FieldIssue {
  /** The API's path: `definition.steps.2.text.ar`. */
  path: string
  /** Where it shows: the trigger card, a step, the settings panel, or above the flow. */
  scope: 'trigger' | 'conditions' | 'settings' | 'step' | 'flow'
  /** The step it belongs to (scope `step`), when that step still exists. */
  stepId: string | null
  /** The field inside the scope: `text.ar`, `template`, `keywords`, `0` (the first condition)… or '' for the whole. */
  field: string
  /** Our own copy for it: `automations.issue.<key>`. */
  key: string
}

const STEP_FIELD_KEYS: Record<string, string> = {
  text: 'text', 'text.ar': 'text', 'text.en': 'text', template: 'template', 'template.params': 'params', minutes: 'minutes', condition: 'condition', then: 'target', else: 'target', next: 'target',
  tag_id: 'tag', user_id: 'person', team_id: 'team', number_id: 'number', key: 'fieldKey', value: 'value', url: 'url', note: 'note', id: 'stepId', type: 'stepType',
}
const TRIGGER_FIELD_KEYS: Record<string, string> = { '': 'trigger', type: 'trigger', keywords: 'keywords', match: 'trigger', reply_ids: 'replyIds', within_hours: 'withinHours', after_minutes: 'afterMinutes', tag_id: 'tag', days: 'days', new_conversation_only: 'trigger' }

/** Turns the API's `errors` into issues the builder can place: on a step, the trigger, the settings, or the flow. */
export function mapIssues(errors: Record<string, string[]> | undefined, steps: readonly Step[]): FieldIssue[] {
  const out: FieldIssue[] = []
  for (const [path, messages] of Object.entries(errors ?? {})) {
    const parts = path.split('.')
    if (parts[0] === 'definition') parts.shift()
    const [head, ...rest] = parts
    const text = messages.join(' ')
    if (head === 'steps' && rest.length && /^\d+$/.test(rest[0]!)) {
      const step = steps[Number(rest[0])]
      const field = rest.slice(1).join('.')
      const base = /^template\.params\.\d+$/.test(field) ? 'template.params' : field
      const key = field === '' ? (/assign/i.test(text) ? 'assignee' : /reach/i.test(text) ? 'unreachable' : 'step') : /^No step is called/.test(text) ? 'target' : STEP_FIELD_KEYS[base] ?? 'step'
      out.push({ path, scope: 'step', stepId: step?.id ?? null, field, key })
    } else if (head === 'steps') {
      out.push({ path, scope: 'flow', stepId: null, field: '', key: /loop/i.test(text) ? 'loop' : /at least/i.test(text) ? 'noSteps' : /Up to/.test(text) ? 'tooManySteps' : 'steps' })
    } else if (head === 'trigger') {
      const field = rest.join('.')
      const base = /^keywords\.\d+$/.test(field) ? 'keywords' : field
      out.push({ path, scope: 'trigger', stepId: null, field, key: field === '' && /Choose/.test(text) ? 'noTrigger' : TRIGGER_FIELD_KEYS[base] ?? 'trigger' })
    } else if (head === 'conditions') {
      out.push({ path, scope: 'conditions', stepId: null, field: rest.join('.'), key: 'condition' })
    } else if (head === 'settings' || head === 'exit' || head === 'name' || head === 'description' || head === 'priority') {
      const field = head === 'settings' ? rest.join('.') : head
      out.push({ path, scope: 'settings', stepId: null, field, key: ({ name: 'name', description: 'description', priority: 'priority', cooldown_minutes: 'cooldown' } as Record<string, string>)[field] ?? 'settings' })
    } else {
      out.push({ path, scope: 'flow', stepId: null, field: '', key: /too big/i.test(text) ? 'tooBig' : 'definition' })
    }
  }
  return out
}
export const issuesOfStep = (issues: readonly FieldIssue[], id: string) => issues.filter((i) => i.scope === 'step' && i.stepId === id)
/** The first issue on a field of a scope (a prefix match: `text` also finds `text.ar`). */
export function issueFor(issues: readonly FieldIssue[], scope: FieldIssue['scope'], field: string, stepId: string | null = null): FieldIssue | undefined {
  return issues.find((i) => i.scope === scope && (scope !== 'step' || i.stepId === stepId) && (i.field === field || i.field.startsWith(`${field}.`)))
}

/** Problem codes of the automations endpoints the UI has its own copy for (`automations.errors.<code>`). */
export const AUTOMATION_ERROR_CODES = ['automation-limit', 'active-limit', 'automation-archived', 'automation-not-active', 'automation-not-paused', 'recipe-not-found', 'version-not-found', 'contact-not-found', 'not-published', 'definition-invalid', 'missing-permission'] as const
/** The i18n key for a failed automations call, or null to fall back to the shared message. */
export function automationErrorKey(code: string): string | null {
  return (AUTOMATION_ERROR_CODES as readonly string[]).includes(code) ? `automations.errors.${code}` : null
}

/** Why a step was skipped or failed, as the API codes it; the ones we have copy for (`automations.code.<key>`). */
export const RUN_CODES = ['window-closed', 'opted-out', 'contact-blocked', 'quiet-hours', 'message-budget-reached', 'missing-variable', 'template-not-approved', 'no-conversation', 'publisher-missing-permission', 'outcome-unknown', 'timeout', 'response-too-large', 'message-cap-reached'] as const
export function runCodeKey(code: string | null | undefined): string | null {
  if (!code) return null
  if ((RUN_CODES as readonly string[]).includes(code)) return `automations.code.${code}`
  return /^http-\d{3}$/.test(code) ? 'automations.code.http' : 'automations.code.other'
}
export const EXIT_REASONS = ['ordered', 'stop', 'handoff', 'archived', 'cart-completed', 'merged'] as const
export const exitKey = (reason: string | null | undefined): string | null => (!reason ? null : (EXIT_REASONS as readonly string[]).includes(reason) ? `automations.exit.${reason}` : 'automations.exit.other')
/** What a test run says a step would do (`automations.would.<key>`), and its chip. */
export const WOULD = ['send', 'wait', 'branch', 'tag', 'untag', 'assign', 'handoff', 'set_field', 'note', 'webhook', 'stop', 'skipped', 'failed'] as const
export const wouldKey = (would: string) => ((WOULD as readonly string[]).includes(would) ? would : 'other')
export const wouldTone = (would: string): ChipTone => (would === 'send' ? 'ok' : would === 'skipped' ? 'warn' : would === 'failed' ? 'bad' : would === 'branch' ? 'info' : 'mute')

// ---------------------------------------------------------------------------------------------------------------
// The list (W41)
// ---------------------------------------------------------------------------------------------------------------
export interface ListTotals { live: number; runs: number; completed: number; messages: number; costMicros: number }
/** The footer row: the numbers of the automations on screen, added up. */
export function listTotals(rows: readonly Automation[], summary: ReadonlyMap<string, SummaryRow>): ListTotals {
  const out: ListTotals = { live: 0, runs: 0, completed: 0, messages: 0, costMicros: 0 }
  for (const a of rows) {
    const s = summary.get(a.id)
    out.live += a.live_runs
    out.runs += s?.runs ?? 0
    out.completed += s?.completed ?? 0
    out.messages += s?.messages ?? 0
    out.costMicros += s?.cost_micros ?? 0
  }
  return out
}
/** How many of each state (archived ones are not in the list the page loads). */
export function statusCounts(rows: readonly Automation[]): Record<'all' | 'active' | 'paused' | 'draft', number> {
  const out = { all: rows.length, active: 0, paused: 0, draft: 0 }
  for (const a of rows) if (a.status === 'active' || a.status === 'paused' || a.status === 'draft') out[a.status]++
  return out
}
/** A name search that ignores case, Arabic diacritics and the alef forms. */
export function matchesSearch(a: Pick<Automation, 'name' | 'description'>, query: string): boolean {
  const fold = (s: string) => s.toLowerCase().normalize('NFKD').replace(/[\u064B-\u065F\u0670\u0640\u0300-\u036f]/g, '').replace(/[أإآٱ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه')
  const q = fold(query.trim())
  return !q || fold(a.name).includes(q) || fold(a.description ?? '').includes(q)
}

/**
 * Moving an automation up or down the answer order. The list is sorted by `priority` (lower answers first; ties:
 * newest first). Returns the priorities to save: only the moved one when a free number sits between its new
 * neighbours, otherwise the whole list is spread out again (step 10, or less when there are many).
 */
export function reorder(rows: readonly Pick<Automation, 'id' | 'priority'>[], id: string, by: -1 | 1): { id: string; priority: number }[] {
  const from = rows.findIndex((r) => r.id === id)
  const to = from + by
  if (from < 0 || to < 0 || to >= rows.length) return []
  const order = [...rows]
  ;[order[from], order[to]] = [order[to]!, order[from]!]
  const before = order[to - 1]?.priority ?? -1
  const after = order[to + 1]?.priority ?? LIMITS.priorityMax + 1
  if (after - before >= 2) return [{ id, priority: before + Math.floor((after - before) / 2) }]
  const step = Math.max(1, Math.min(10, Math.floor(LIMITS.priorityMax / order.length)))
  return order.map((r, i) => ({ id: r.id, priority: Math.min(LIMITS.priorityMax, (i + 1) * step) })).filter((p) => rows.find((r) => r.id === p.id)!.priority !== p.priority)
}

/** Recipes by category, with "all" first; and whether one is already installed (an automation that came from it). */
export function recipeCategories(recipes: readonly Recipe[]): { key: string; count: number }[] {
  const counts = new Map<string, number>()
  for (const r of recipes) counts.set(r.category, (counts.get(r.category) ?? 0) + 1)
  return [{ key: 'all', count: recipes.length }, ...[...counts].map(([key, count]) => ({ key, count }))]
}
export const RECIPE_CATEGORIES = ['orders', 'marketing', 'conversations', 'faq'] as const
export const recipeInUse = (recipe: Recipe, rows: readonly Automation[]) => rows.find((a) => a.recipe_key === recipe.key && a.status !== 'archived') ?? null

// ---------------------------------------------------------------------------------------------------------------
// Runs (W42)
// ---------------------------------------------------------------------------------------------------------------
/** A run's place: the step it is on (or last took), from the version it started with. */
export function runStep(run: Pick<Run, 'current_step' | 'version_id'>, versions: readonly Version[]): Step | null {
  if (!run.current_step) return null
  return versions.find((v) => v.id === run.version_id)?.definition?.steps?.find((s) => s.id === run.current_step) ?? null
}
/** The messages a run sent: its steps that carry a message. */
export const messagesSent = (steps: readonly RunStep[]) => steps.filter((s) => s.message_id).length
/** Share of runs that finished, of those started; null when none started. */
export const finishedShare = (s: Pick<SummaryRow, 'runs' | 'completed'> | undefined): number | null => (s && s.runs > 0 ? s.completed / s.runs : null)
