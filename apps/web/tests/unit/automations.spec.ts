import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import {
  ATTRIBUTE_OPS, AUTOMATION_ERROR_CODES, AUTOMATION_STATUSES, automationError, blankCondition, blankTrigger, CODES, codeKey, CONDITION_FIELDS, conditionOk, EXITS, exitKey, flowIssues, joinWait, parseKeywords, recipeMissing,
  refusedIssues, reorder, RUN_STATUSES, sends, splitWait, stepIssues, TRIGGER_GROUPS, unknownVariables, VARIABLES, variablesFor,
} from '../../layers/automations/utils/automations'
import { blankStep, readFlow, STEP_TYPES, type Definition } from '../../layers/automations/utils/flow'

const get = (o: unknown, path: string): unknown => path.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), o)
const both = (key: string) => {
  for (const [lang, l] of [['ar', ar], ['en', en]] as const) expect(get(l, key), `${lang}: ${key}`).toBeTypeOf('string')
}
const flow = (d: Definition) => readFlow(d)
const ok = { id: 'hi', type: 'send_text' as const, text: { ar: 'أهلاً {{contact.first_name}}' } }

describe('words for everything the API can answer', () => {
  it('names every trigger, step, condition, state and code in both languages', () => {
    for (const t of TRIGGER_GROUPS.flatMap((g) => g.types)) both(`automations.triggers.${t}.title`)
    for (const s of STEP_TYPES) { both(`automations.steps.${s}.title`); both(`automations.steps.${s}.body`) }
    for (const [f, r] of Object.entries(CONDITION_FIELDS)) {
      both(`automations.fields.${f.replace('.', '_')}`)
      for (const o of r.ops) { both(`automations.ops.${o}`); both(`automations.sentence.${o}`) }
      if (r.kind === 'bool') for (const y of ['yes', 'no']) both(`automations.facts.${f.replace('.', '_')}.${y}`)
    }
    for (const o of ATTRIBUTE_OPS) { both(`automations.ops.${o}`); both(`automations.sentence.${o}`) }
    for (const s of AUTOMATION_STATUSES) both(`automations.status.${s}`)
    for (const s of RUN_STATUSES) both(`automations.runStatus.${s}`)
    for (const c of [...CODES, 'other']) both(`automations.codes.${c}`)
    for (const c of [...EXITS, 'other']) both(`automations.exits.${c}`)
    for (const c of [...AUTOMATION_ERROR_CODES, 'gone']) both(`automations.errors.${c}`)
    for (const v of VARIABLES) both(`automations.variables.${v.replace('.', '_')}`)
    for (const f of ['tag_id', 'team_id', 'user_id', 'number_id', 'key', 'url', 'template', 'condition']) both(`automations.issues.refused-${f}`)
  })

  it('never shows a code it has no words for', () => {
    expect(codeKey('something-new')).toBe('automations.codes.other')
    expect(exitKey(null)).toBe('automations.exits.other')
    expect(automationError({ status: 409, code: 'active-limit' })).toBe('automations.errors.active-limit')
    expect(automationError({ status: 422, code: 'validation-failed' })).toBe('automations.errors.definition-invalid')
    expect(automationError({ status: 500, code: 'server-error' })).toBe('errors.server-error')
  })
})

describe('what still stops a publish', () => {
  const codes = (d: Definition) => flowIssues(flow(d)).map((i) => `${i.at}:${i.code}`)

  it('wants a start and a step', () => {
    expect(codes({})).toEqual(['trigger:trigger-missing', 'flow:no-steps'])
    expect(codes({ trigger: { type: 'order_created' }, steps: [ok] })).toEqual([])
  })

  it('checks each trigger as the API does', () => {
    const t = (trigger: Definition['trigger']) => codes({ trigger, steps: [ok] })
    expect(t({ type: 'keyword', keywords: [] })).toEqual(['trigger:keywords-missing'])
    expect(t({ type: 'customer_inactive', days: 6 })).toEqual(['trigger:days-range'])
    expect(t({ type: 'cart_abandoned', after_minutes: 14 })).toEqual(['trigger:cart-range'])
    expect(t({ type: 'campaign_reply', within_hours: 169 })).toEqual(['trigger:reply-range'])
    expect(t({ type: 'contact_tagged' })).toEqual(['trigger:tag-missing'])
    for (const type of ['cart_abandoned', 'campaign_reply', 'customer_inactive', 'message_received'] as const) expect(t(blankTrigger(type))).toEqual([])
  })

  it('has words for every issue it can raise, on every kind of step', () => {
    for (const type of STEP_TYPES) for (const c of stepIssues({ ...blankStep(type, 'x'), ...(type === 'branch' ? { condition: undefined } : {}) })) both(`automations.issues.${c}`)
    expect(stepIssues({ id: 'x', type: 'send_text', text: { ar: '', en: ' ' } })).toEqual(['text-empty'])
    expect(stepIssues({ id: 'x', type: 'send_text', text: { en: 'x'.repeat(1025) } })).toEqual(['text-long'])
    expect(stepIssues({ id: 'x', type: 'send_text', text: { en: 'Hi {{contact.phone}}' } })).toEqual(['variable-unknown'])
    expect(stepIssues({ id: 'x', type: 'send_template', template: { name: 'a', language: 'ar', params: ['', 'x'] } })).toEqual(['params-empty'])
    expect(stepIssues({ id: 'x', type: 'wait', minutes: 129_601 })).toEqual(['wait-range'])
    expect(stepIssues({ id: 'x', type: 'webhook', url: 'http://a.test' })).toEqual(['url'])
    expect(stepIssues({ id: 'x', type: 'assign', team_id: 't' })).toEqual([])
  })

  it('refuses an order\'s number where there is no order', () => {
    const s = { id: 'x', type: 'send_text' as const, text: { en: 'Order {{order.number}}' } }
    expect(stepIssues(s, 'message_received')).toEqual(['variable-unusable'])
    expect(stepIssues(s, 'order_shipped')).toEqual([])
    expect(variablesFor('cart_abandoned')).toEqual(['contact.first_name', 'contact.name', 'cart.url', 'cart.total'])
    expect(unknownVariables('{{ contact.name }} {{nope}}')).toEqual(['nope'])
  })

  it('puts the API\'s refusal on the step it is about', () => {
    const sent: Definition = { trigger: { type: 'order_created' }, steps: [ok, { id: 't', type: 'tag', tag_id: 'gone' }] }
    expect(refusedIssues({ 'definition.steps.1.tag_id': ['…'], 'definition.steps.0.text.ar': ['…'], 'definition.trigger': ['…'], 'definition.steps': ['…'] }, sent)).toEqual([
      { at: 't', code: 'refused-tag_id' }, { at: 'hi', code: 'refused' }, { at: 'trigger', code: 'refused' }, { at: 'flow', code: 'refused' },
    ])
    expect(refusedIssues(undefined, sent)).toEqual([])
  })

  it('knows a flow that sends from one that does not', () => {
    expect(sends(flow({ steps: [ok] }))).toBe(true)
    expect(sends(flow({ steps: [{ id: 'w', type: 'wait', minutes: 1 }] }))).toBe(false)
  })
})

describe('conditions, words and waits', () => {
  it('starts a condition with a value that is valid where one can be guessed', () => {
    for (const f of Object.keys(CONDITION_FIELDS)) expect(conditionOk(blankCondition(f)), f).toBe(!['contact.tag', 'contact.segment', 'message.reply_id'].includes(f))
    expect(conditionOk({ field: 'contact.attribute.size', op: 'exists' })).toBe(true)
    expect(conditionOk({ field: 'contact.attribute.size', op: 'eq', value: '' })).toBe(false)
    expect(conditionOk({ field: 'order.status', op: 'in', value: [] })).toBe(false)
    expect(conditionOk({ field: 'contact.orders', op: 'gte', value: '3' })).toBe(false)
  })

  it('reads words typed with either comma, once each', () => {
    expect(parseKeywords('السعر، price\nPrice , ,كام')).toEqual(['السعر', 'price', 'كام'])
    expect(parseKeywords(Array.from({ length: 40 }, (_, i) => `w${i}`).join())).toHaveLength(30)
  })

  it('shows a wait in the largest whole unit', () => {
    expect(splitWait(4320)).toEqual({ n: 3, unit: 'days' })
    expect(splitWait(90)).toEqual({ n: 90, unit: 'minutes' })
    expect(splitWait(120)).toEqual({ n: 2, unit: 'hours' })
    expect(joinWait(1.5, 'hours')).toBe(90)
  })

  it('says which templates of a recipe are not approved in this language', () => {
    expect(recipeMissing({ templates: ['abandoned_cart'] }, 'ar', new Set(['abandoned_cart_ar']))).toEqual([])
    expect(recipeMissing({ templates: ['abandoned_cart'] }, 'en', new Set(['abandoned_cart_ar']))).toEqual(['abandoned_cart'])
  })
})

describe('the order automations answer in', () => {
  const list = (...p: number[]) => p.map((priority, i) => ({ id: 'abcdefgh'[i]!, priority }))
  /** The list after the patches, sorted as the API would (ties keep their order). */
  const after = (l: ReturnType<typeof list>, from: number, to: number) => {
    const patches = reorder(l, from, to)
    const rows = [...l]
    rows.splice(to, 0, rows.splice(from, 1)[0]!)
    return { n: patches.length, order: rows.map((r) => patches.find((p) => p.id === r.id)?.priority ?? r.priority), ids: rows.map((r) => r.id).join('') }
  }

  it('saves as little as possible', () => {
    expect(after(list(100, 100, 100), 2, 0)).toEqual({ n: 1, order: [99, 100, 100], ids: 'cab' })
    expect(after(list(100, 100, 100), 0, 2)).toEqual({ n: 1, order: [100, 100, 101], ids: 'bca' })
    expect(after(list(10, 20, 30), 2, 1)).toEqual({ n: 1, order: [10, 15, 20], ids: 'acb' })
    expect(reorder(list(10, 20), 1, 1)).toEqual([])
    expect(reorder(list(10, 20), 0, 5)).toEqual([])
  })

  it('always ends in the order asked for, inside 0 to 1000', () => {
    for (const p of [[0, 0, 0, 0], [1000, 1000, 1000], [0, 1, 2, 1000], [999, 1000, 1000], [100, 100, 100, 100, 100]]) {
      for (let from = 0; from < p.length; from++) for (let to = 0; to < p.length; to++) {
        if (from === to) continue
        const { order } = after(list(...p), from, to)
        expect(order.every((x) => x >= 0 && x <= 1000)).toBe(true)
        // the moved one sits strictly between its neighbours, whatever the ties around it
        if (to > 0) expect(order[to]!).toBeGreaterThan(order[to - 1]!)
        if (to < order.length - 1) expect(order[to]!).toBeLessThan(order[to + 1]!)
        for (let i = 1; i < order.length; i++) expect(order[i]!).toBeGreaterThanOrEqual(order[i - 1]!)
      }
    }
  })
})
