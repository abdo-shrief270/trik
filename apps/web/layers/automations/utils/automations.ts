/**
 * What the automation screens decide without the network (W40 to W42): triggers, conditions, checks before publishing,
 * the order of the list, and the refusals of the API in the seller's words. Tested in tests/unit/automations.spec.ts.
 * The rules mirror apps/api/modules/Automations (Domain\Definition, Domain\Condition), which still decides.
 */
import type { components } from '~/types/api'
import { ApiError, problemMessageKey, type ApiProblem } from '../../../app/utils/problem'
import type { IconName } from '../../ui/utils/icons'
import type { ChipTone } from '../../ui/utils/kit'
import { layoutFlow, type Condition, type Definition, type Flow, type Step, type StepType, type Trigger, type TriggerType } from './flow'

export type Automation = components['schemas']['Automation']
export type AutomationDetail = components['schemas']['AutomationDetail']
export type AutomationStatus = components['schemas']['AutomationStatus']
export type AutomationRecipe = components['schemas']['AutomationRecipe']
export type AutomationRun = components['schemas']['AutomationRun']
export type RunStatus = components['schemas']['AutomationRunStatus']

export const AUTOMATION_STATUSES: readonly AutomationStatus[] = ['active', 'paused', 'draft', 'archived']
export const isAutomationStatus = (v: unknown): v is AutomationStatus => (AUTOMATION_STATUSES as readonly unknown[]).includes(v)
export const statusTone = (s: AutomationStatus): ChipTone => ({ active: 'ok', paused: 'warn', draft: 'mute', archived: 'mute' } as const)[s]
export const RUN_STATUSES: readonly RunStatus[] = ['running', 'waiting', 'completed', 'exited', 'failed']
export const runTone = (s: RunStatus): ChipTone => ({ running: 'info', waiting: 'warn', completed: 'ok', exited: 'mute', failed: 'bad' } as const)[s]

// ---- triggers -----------------------------------------------------------------------------------------------------------

export const TRIGGER_GROUPS: readonly { id: string; types: readonly TriggerType[] }[] = [
  { id: 'orders', types: ['order_created', 'order_confirmed', 'order_shipped', 'order_out_for_delivery', 'order_delivery_failed', 'order_delivered', 'order_refused', 'order_cancelled'] },
  { id: 'messages', types: ['message_received', 'keyword', 'button_reply', 'campaign_reply'] },
  { id: 'customers', types: ['cart_abandoned', 'customer_inactive', 'contact_tagged'] },
]
/** A trigger of this type with what the API needs filled with its defaults. */
export function blankTrigger(type: TriggerType): Trigger {
  switch (type) {
    case 'keyword': return { type, keywords: [], match: 'word' }
    case 'cart_abandoned': return { type, after_minutes: 60 }
    case 'campaign_reply': return { type, within_hours: 72 }
    case 'customer_inactive': return { type, days: 60 }
    default: return { type }
  }
}
export function triggerIcon(type: string | null | undefined): IconName {
  if (!type) return 'bolt'
  if (type.startsWith('order_')) return type === 'order_shipped' || type.includes('deliver') ? 'truck' : 'orders'
  return ({ message_received: 'chat', keyword: 'chat', button_reply: 'chat', campaign_reply: 'megaphone', cart_abandoned: 'orders', customer_inactive: 'clock', contact_tagged: 'tag' } as Record<string, IconName>)[type] ?? 'bolt'
}
/** Words typed as "price, how much" (or one a line) as the list the API takes: trimmed, once each, 30 at most. */
export function parseKeywords(text: string): string[] {
  const seen = new Set<string>()
  return text.split(/[,،\n]/).map((k) => k.trim().slice(0, 100)).filter((k) => k && !seen.has(k.toLowerCase()) && !!seen.add(k.toLowerCase())).slice(0, 30)
}

// ---- steps --------------------------------------------------------------------------------------------------------------

export const STEP_LOOK: Record<StepType, { icon: IconName; tone: string; permission?: string }> = {
  send_text: { icon: 'chat', tone: 'bg-success-bg text-success' },
  send_template: { icon: 'chat', tone: 'bg-success-bg text-success' },
  wait: { icon: 'clock', tone: 'bg-surface-sunken text-soft' },
  branch: { icon: 'activity', tone: 'bg-warning-bg text-warning' },
  tag: { icon: 'tag', tone: 'bg-indigo-soft text-indigo-strong', permission: 'inbox.conversations.reply' },
  assign: { icon: 'user', tone: 'bg-indigo-soft text-indigo-strong', permission: 'inbox.conversations.assign' },
  handoff: { icon: 'users', tone: 'bg-indigo-soft text-indigo-strong', permission: 'inbox.conversations.assign' },
  set_field: { icon: 'edit', tone: 'bg-indigo-soft text-indigo-strong', permission: 'contacts.contacts.update' },
  create_note: { icon: 'note', tone: 'bg-indigo-soft text-indigo-strong', permission: 'inbox.conversations.reply' },
  webhook: { icon: 'link', tone: 'bg-surface-sunken text-soft' },
  stop: { icon: 'ban', tone: 'bg-danger-bg text-danger' },
}
export const isMessage = (s: Pick<Step, 'type'>) => s.type === 'send_text' || s.type === 'send_template'

export const VARIABLES = ['contact.first_name', 'contact.name', 'order.number', 'order.total', 'order.status', 'order.tracking_url', 'order.tracking_page', 'order.tracking_number', 'order.courier', 'cart.url', 'cart.total', 'keyword'] as const
/** The variables this trigger can fill: an order's only on order triggers, a cart's on carts, the word on keywords. */
export function variablesFor(trigger: TriggerType | null | undefined): string[] {
  return VARIABLES.filter((v) => {
    if (v.startsWith('order.')) return !!trigger?.startsWith('order_')
    if (v.startsWith('cart.')) return trigger === 'cart_abandoned'
    return v !== 'keyword' || trigger === 'keyword'
  })
}
export const unknownVariables = (text: string): string[] => [...text.matchAll(/\{\{\s*([^}]*?)\s*\}\}/g)].map((m) => m[1] ?? '').filter((v) => !(VARIABLES as readonly string[]).includes(v))

export const MAX_WAIT = 129_600
export type WaitUnit = 'minutes' | 'hours' | 'days'
const UNIT: Record<WaitUnit, number> = { minutes: 1, hours: 60, days: 1440 }
export function splitWait(minutes: number): { n: number; unit: WaitUnit } {
  if (minutes >= 1440 && minutes % 1440 === 0) return { n: minutes / 1440, unit: 'days' }
  return minutes >= 60 && minutes % 60 === 0 ? { n: minutes / 60, unit: 'hours' } : { n: minutes, unit: 'minutes' }
}
export const joinWait = (n: number, unit: WaitUnit) => Math.round(n * UNIT[unit])

// ---- conditions ---------------------------------------------------------------------------------------------------------

export type ValueKind = 'language' | 'tag' | 'tier' | 'int' | 'bool' | 'segment' | 'status' | 'money' | 'payment' | 'text'
export const CONDITION_FIELDS: Record<string, { ops: readonly string[]; kind: ValueKind }> = {
  'contact.language': { ops: ['eq', 'neq'], kind: 'language' },
  'contact.tag': { ops: ['has', 'not_has'], kind: 'tag' },
  'contact.tier': { ops: ['eq', 'neq'], kind: 'tier' },
  'contact.orders': { ops: ['gte', 'lte', 'eq'], kind: 'int' },
  'contact.marketing_consent': { ops: ['is'], kind: 'bool' },
  'contact.segment': { ops: ['member', 'not_member'], kind: 'segment' },
  'order.status': { ops: ['eq', 'neq', 'in'], kind: 'status' },
  'order.total': { ops: ['gte', 'lte'], kind: 'money' },
  'order.payment': { ops: ['eq', 'neq'], kind: 'payment' },
  'conversation.window_open': { ops: ['is'], kind: 'bool' },
  'time.business_hours': { ops: ['is'], kind: 'bool' },
  'message.reply_id': { ops: ['eq', 'neq', 'in'], kind: 'text' },
}
export const ATTRIBUTE = 'contact.attribute.'
export const ATTRIBUTE_OPS = ['eq', 'neq', 'contains', 'exists', 'not_exists'] as const
export const fieldRule = (field: string): { ops: readonly string[]; kind: ValueKind } | null => (field.startsWith(ATTRIBUTE) ? { ops: ATTRIBUTE_OPS, kind: 'text' } : CONDITION_FIELDS[field] ?? null)
export const needsValue = (op: string) => op !== 'exists' && op !== 'not_exists'
export const ORDER_STATUSES = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned', 'cancelled'] as const

/** A condition on this field, with a first value that is valid where one can be guessed. */
export function blankCondition(field: string): Condition {
  const rule = fieldRule(field) ?? CONDITION_FIELDS['contact.orders']!
  const value: Record<ValueKind, unknown> = { language: 'ar', tag: '', tier: 'vip', int: 1, bool: true, segment: '', status: 'confirmed', money: 100_000, payment: 'cod', text: '' }
  return { field, op: rule.ops[0] as Condition['op'], value: value[rule.kind] }
}
export function conditionOk(c: Condition | null | undefined): boolean {
  const rule = c ? fieldRule(c.field) : null
  if (!c || !rule || !rule.ops.includes(c.op)) return false
  if (!needsValue(c.op)) return true
  if (c.op === 'in') return Array.isArray(c.value) && c.value.length > 0 && c.value.length <= 10
  if (rule.kind === 'bool') return typeof c.value === 'boolean'
  if (rule.kind === 'int' || rule.kind === 'money') return Number.isInteger(c.value) && (c.value as number) >= 0
  return typeof c.value === 'string' && c.value.trim() !== ''
}

// ---- checks before publishing -------------------------------------------------------------------------------------------

/** Something to fix: on the start (`trigger`), a step (its id) or the whole (`flow`); `code` is `automations.issues.<code>`. */
export interface Issue { at: string; code: string }

export function stepIssues(s: Step, trigger: TriggerType | null = null): string[] {
  const texts = (t: Step['text']) => (typeof t === 'string' ? [t] : [t?.ar ?? '', t?.en ?? '']).filter((x) => x.trim())
  const known = (list: string[]) => list.flatMap(unknownVariables).length === 0
  const usable = (list: string[]) => { const may = variablesFor(trigger); return !trigger || list.every((t) => [...t.matchAll(/\{\{\s*([^}]*?)\s*\}\}/g)].every((m) => may.includes(m[1] ?? ''))) }
  const words = (list: string[], max: number, empty: string): string[] =>
    !list.length ? [empty] : list.some((t) => t.length > max) ? ['text-long'] : !known(list) ? ['variable-unknown'] : !usable(list) ? ['variable-unusable'] : []
  switch (s.type) {
    case 'send_text': return words(texts(s.text), 1024, 'text-empty')
    case 'create_note': return words(texts(s.text), 1000, 'note-empty')
    case 'send_template': {
      if (!s.template?.name || !s.template.language) return ['template-missing']
      const params = s.template.params ?? []
      return params.some((p) => !p.trim()) ? ['params-empty'] : params.length ? words(params, 200, 'params-empty') : []
    }
    case 'wait': return Number.isInteger(s.minutes) && s.minutes! >= 1 && s.minutes! <= MAX_WAIT ? [] : ['wait-range']
    case 'branch': return conditionOk(s.condition) ? [] : ['condition']
    case 'tag': return s.tag_id ? [] : ['tag-missing']
    case 'assign': return s.user_id || s.team_id ? [] : ['assign-missing']
    case 'set_field': return s.key ? [] : ['field-missing']
    case 'webhook': return /^https:\/\/[^\s/]+/i.test(s.url ?? '') && (s.url ?? '').length <= 2048 ? [] : ['url']
    default: return []
  }
}

/** Everything that would make the API refuse to publish, as far as it can be known here. Empty: ready. */
export function flowIssues(flow: Flow): Issue[] {
  const out: Issue[] = []
  const t = flow.trigger
  if (!t) out.push({ at: 'trigger', code: 'trigger-missing' })
  else if (t.type === 'keyword' && !t.keywords?.length) out.push({ at: 'trigger', code: 'keywords-missing' })
  else if (t.type === 'contact_tagged' && !t.tag_id) out.push({ at: 'trigger', code: 'tag-missing' })
  else if (t.type === 'customer_inactive' && !(Number.isInteger(t.days) && t.days! >= 7 && t.days! <= 365)) out.push({ at: 'trigger', code: 'days-range' })
  else if (t.type === 'cart_abandoned' && t.after_minutes !== undefined && !(Number.isInteger(t.after_minutes) && t.after_minutes >= 15 && t.after_minutes <= 10_080)) out.push({ at: 'trigger', code: 'cart-range' })
  else if (t.type === 'campaign_reply' && t.within_hours !== undefined && !(Number.isInteger(t.within_hours) && t.within_hours >= 1 && t.within_hours <= 168)) out.push({ at: 'trigger', code: 'reply-range' })
  if (flow.conditions.some((c) => !conditionOk(c))) out.push({ at: 'trigger', code: 'condition' })
  if (!flow.steps.length) out.push({ at: 'flow', code: 'no-steps' })
  for (const s of flow.steps) for (const code of stepIssues(s, t?.type ?? null)) out.push({ at: s.id, code })
  for (const s of layoutFlow(flow).loose) out.push({ at: s.id, code: 'unreachable' })
  return out
}
/** Does the flow send anything, ever? (Publishing one that does asks first with other words.) */
export const sends = (flow: Pick<Flow, 'steps'>) => flow.steps.some(isMessage)

/** The API's `errors` of a refused definition (422), by path, as issues on our own steps (paths count in the list we sent). */
export function refusedIssues(errors: Record<string, string[]> | undefined, sent: Definition): Issue[] {
  const out = new Map<string, Issue>()
  for (const path of Object.keys(errors ?? {})) {
    const [, part, index, field] = path.match(/^definition\.(trigger|conditions|steps)(?:\.(\d+))?(?:\.(\w+))?/) ?? []
    const step = part === 'steps' && index !== undefined ? sent.steps?.[Number(index)] : undefined
    const code = field && ['tag_id', 'team_id', 'user_id', 'number_id', 'key', 'url', 'template', 'condition'].includes(field) ? `refused-${field}` : 'refused'
    const issue = { at: step?.id ?? (part === 'trigger' || part === 'conditions' ? 'trigger' : 'flow'), code }
    out.set(`${issue.at}:${issue.code}`, issue)
  }
  return [...out.values()]
}

// ---- the list's order ---------------------------------------------------------------------------------------------------

/**
 * Moves an automation in the list and answers the priorities to save (lower answers first). As few as possible: the moved
 * one takes a number between its new neighbours; only where there is no room do the ones after it move on.
 */
export function reorder(list: readonly { id: string; priority: number }[], from: number, to: number): { id: string; priority: number }[] {
  if (from === to || !list[from] || to < 0 || to >= list.length) return []
  const rows = list.map((a) => ({ ...a }))
  const [moved] = rows.splice(from, 1)
  rows.splice(to, 0, moved!)
  const before = rows[to - 1]?.priority
  const after = rows[to + 1]?.priority
  moved!.priority = before === undefined ? after! - 1 : after === undefined ? before + 1 : after - before > 1 ? before + Math.floor((after - before) / 2) : before + 1
  for (let i = to + 1; i < rows.length && rows[i]!.priority <= rows[i - 1]!.priority; i++) rows[i]!.priority = rows[i - 1]!.priority + 1
  // out of the API's 0 to 1000: number them all again
  if (rows.some((r) => r.priority < 0 || r.priority > 1000)) rows.forEach((r, i) => (r.priority = (i + 1) * Math.max(1, Math.min(10, Math.floor(1000 / rows.length)))))
  return rows.filter((r) => list.find((a) => a.id === r.id)!.priority !== r.priority)
}

// ---- problems -----------------------------------------------------------------------------------------------------------

export const AUTOMATION_ERROR_CODES = ['automation-limit', 'active-limit', 'automation-archived', 'automation-not-active', 'automation-not-paused', 'definition-invalid', 'missing-permission', 'not-published', 'contact-not-found', 'version-not-found', 'recipe-not-found', 'automation-changed'] as const
/** The automation as it is now, on 409 `automation-changed`; null for any other failure. */
export function automationNow(e: unknown): AutomationDetail | null {
  const current = e instanceof ApiError && e.code === 'automation-changed' ? (e.problem.extra?.current as AutomationDetail | undefined) : undefined
  return current && typeof current.revision === 'string' ? current : null
}

export function automationError(p: ApiProblem): string {
  if ((AUTOMATION_ERROR_CODES as readonly string[]).includes(p.code)) return `automations.errors.${p.code}`
  if (p.status === 422) return 'automations.errors.definition-invalid'
  if (p.status === 404) return 'automations.errors.gone'
  return problemMessageKey(p)
}

/** Why a step was skipped or failed, or a run stopped (`automations.codes.<code>`); one this build has no words for reads "other". */
export const CODES = [
  'window-closed', 'opted-out', 'contact-blocked', 'quiet-hours', 'message-budget-reached', 'missing-variable', 'template-not-approved', 'template-category-not-allowed', 'templates-unavailable', 'no-conversation', 'no-contact',
  'no-number', 'number-disconnected', 'empty-text', 'publisher-missing-permission', 'message-cap-reached', 'outcome-unknown', 'invalid-field', 'no-author', 'sandbox', 'error', 'step-missing', 'version-missing',
] as const
export const codeKey = (code: unknown): string => `automations.codes.${(CODES as readonly unknown[]).includes(code) ? code : 'other'}`
export const EXITS = ['ordered', 'stop', 'handoff', 'archived', 'cart-completed', 'merged'] as const
export const exitKey = (reason: unknown): string => `automations.exits.${(EXITS as readonly unknown[]).includes(reason) ? reason : 'other'}`

/** Is every template of a recipe approved, in this language? `names`: the approved templates' names. */
export const recipeMissing = (recipe: Pick<AutomationRecipe, 'templates'>, language: string, names: ReadonlySet<string>): string[] => recipe.templates.filter((n) => !names.has(`${n}_${language === 'en' ? 'en' : 'ar'}`))
