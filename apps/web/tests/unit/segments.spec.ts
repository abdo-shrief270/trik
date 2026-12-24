import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import {
  FIELDS, addTo, definitionKey, draftProblems, editNode, fieldKey, fromDefinition, isGroup, levelsOf, newGroup, newRule, opsFor, ruleValue, rulesOf, toDefinition, withField, type DraftRule,
} from '../../layers/crm/utils/segments'

const TAG = '0b9c1d2e-6a43-4c55-9f1e-000000000001'
const SAVED = {
  match: 'all', rules: [
    { field: 'consent.marketing', op: 'is', value: 'granted' },
    { field: 'orders.last_order', op: 'before_days', value: 90 },
    { match: 'any', rules: [{ field: 'tier', op: 'in', value: ['vip', 'regular'] }, { field: 'orders.total_value', op: 'gte', value: 150050 }] },
    { field: 'blocked', op: 'is', value: false },
    { field: 'engagement.last_message', op: 'never' },
    { field: 'tag', op: 'has', value: TAG },
  ],
}
const attributes = [
  { key: 'size', label: 'Size', type: 'select' as const, options: ['M', 'L'] },
  { key: 'children', label: 'Children', type: 'number' as const, options: [] },
  { key: 'birthday', label: 'Birthday', type: 'date' as const, options: [] },
]
const rule = (over: Partial<DraftRule>): DraftRule => ({ id: 'r', field: 'name', op: 'contains', value: '', list: [], ...over })

describe('segment definitions', () => {
  it('goes to a draft and back without changing', () => {
    const draft = fromDefinition(SAVED)
    expect(toDefinition(draft)).toEqual(SAVED)
    expect(draftProblems(draft)).toEqual({})
    expect(rulesOf(draft)).toHaveLength(7)
    expect(levelsOf(draft)).toBe(2)
    // money is typed in pounds, sent in piastres
    expect(rulesOf(draft).find((r) => r.field === 'orders.total_value')?.value).toBe('1500.50')
  })
  it('compares definitions as values: jsonb keeps neither key order nor the order of a list', () => {
    expect(definitionKey({ rules: [{ value: ['vip', 'regular'], op: 'in', field: 'tier' }], match: 'any' })).toBe(definitionKey({ match: 'any', rules: [{ field: 'tier', op: 'in', value: ['regular', 'vip'] }] }))
    expect(definitionKey({ match: 'any', rules: [] })).not.toBe(definitionKey({ match: 'all', rules: [] }))
    expect(definitionKey({ match: 'all', rules: [{ field: 'blocked', op: 'is', value: false }] })).not.toBe(definitionKey({ match: 'all', rules: [{ field: 'blocked', op: 'is', value: true }] }))
  })
  it('reads anything malformed as an empty group', () => {
    expect(toDefinition(fromDefinition(null))).toEqual({ match: 'all', rules: [] })
    expect(toDefinition(fromDefinition({ rules: ['x', 3] }))).toEqual({ match: 'all', rules: [] })
  })
  it('stops at a rule this build does not know instead of dropping it', () => {
    const draft = fromDefinition({ match: 'all', rules: [{ field: 'future.field', op: 'is', value: 1 }] })
    expect(Object.values(draftProblems(draft))).toEqual(['unknown'])
  })
})

describe('segment values', () => {
  it('takes Arabic digits and refuses what the API would', () => {
    expect(ruleValue(rule({ field: 'orders.last_order', op: 'before_days', value: '٩٠' }))).toEqual({ value: 90 })
    expect(ruleValue(rule({ field: 'orders.last_order', op: 'before_days', value: '0' }))).toEqual({ problem: 'days' })
    expect(ruleValue(rule({ field: 'orders.last_order', op: 'before_days', value: '3651' }))).toEqual({ problem: 'days' })
    expect(ruleValue(rule({ field: 'orders.count', op: 'gte', value: '2.5' }))).toEqual({ problem: 'number' })
    expect(ruleValue(rule({ field: 'orders.count', op: 'gte', value: '0' }))).toEqual({ value: 0 })
    expect(ruleValue(rule({ field: 'orders.total_value', op: 'gte', value: '1,500.50' }))).toEqual({ value: 150050 })
    expect(ruleValue(rule({ field: 'orders.total_value', op: 'gte', value: 'abc' }))).toEqual({ problem: 'money' })
    expect(ruleValue(rule({ field: 'tier', op: 'in' }))).toEqual({ problem: 'required' })
    expect(ruleValue(rule({ value: 'x'.repeat(101) }))).toEqual({ problem: 'tooLong' })
    expect(ruleValue(rule({ op: 'exists' }))).toEqual({})
  })
  it('types a custom field by its schema', () => {
    expect(ruleValue(rule({ field: 'attribute.children', op: 'gte', value: '٢' }), attributes)).toEqual({ value: 2 })
    expect(ruleValue(rule({ field: 'attribute.children', op: 'gte', value: 'two' }), attributes)).toEqual({ problem: 'number' })
    expect(ruleValue(rule({ field: 'attribute.birthday', op: 'lt', value: '1994' }), attributes)).toEqual({ problem: 'date' })
    expect(ruleValue(rule({ field: 'attribute.size', op: 'eq', value: 'L' }), attributes)).toEqual({ value: 'L' })
    // a field that was removed since: the API refuses it, so the rule asks to be taken out
    expect(ruleValue(rule({ field: 'attribute.gone', op: 'exists' }), attributes)).toEqual({ problem: 'unknown' })
    expect(opsFor('attribute.size', attributes)).not.toContain('gt')
    expect(opsFor('attribute.children', attributes)).toContain('gt')
  })
})

describe('editing a draft', () => {
  it('changes one node and shares the rest', () => {
    const draft = fromDefinition(SAVED)
    const inner = draft.rules.find(isGroup)!
    const next = addTo(draft, inner.id, newRule('language'))
    expect(rulesOf(next)).toHaveLength(8)
    expect(rulesOf(draft)).toHaveLength(7)
    expect(next.rules[0]).toBe(draft.rules[0])
    expect(editNode(draft, 'nobody', () => null)).toBe(draft)
    expect(editNode(next, inner.id, () => null).rules.some(isGroup)).toBe(false)
  })
  it('starts a rule over when its field changes', () => {
    const first = { ...newRule('orders.count'), value: '3' }
    const next = withField(first, 'flag', [])
    expect(next).toMatchObject({ id: first.id, field: 'flag', op: 'has', value: 'refusals' })
    expect(withField(first, 'orders.count', [])).toBe(first)
  })
  it('asks for a rule in an empty group, not in an empty segment', () => {
    expect(draftProblems(newGroup('all'))).toEqual({})
    const draft = newGroup('all', [newGroup('any')])
    expect(Object.values(draftProblems(draft))).toEqual(['emptyGroup'])
  })
})

it('has words for every field, operator and problem in both languages', () => {
  for (const tree of [ar, en]) {
    for (const f of FIELDS) {
      expect(tree.crm.segments.field).toHaveProperty(fieldKey(f.field))
      for (const op of f.ops) expect(tree.crm.segments.op).toHaveProperty(op)
    }
    for (const a of attributes) for (const op of opsFor(`attribute.${a.key}`, attributes)) expect(tree.crm.segments.op).toHaveProperty(op)
  }
})
