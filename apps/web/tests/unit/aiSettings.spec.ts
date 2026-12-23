import { describe, expect, it } from 'vitest'
import { aiBody, aiForm, handoffGroups, periodBefore, validateAi, withAction } from '../../layers/settings/utils/ai'

describe('AI agent settings (S20)', () => {
  it('sends only what changed, and a pair of texts together', () => {
    const f = { ...aiForm({ greeting: { ar: 'أهلا', en: null } }), greeting_en: 'Hi', budget: '12.5' }
    expect(aiBody(f, ['greeting_en', 'budget'])).toEqual({ greeting: { ar: 'أهلا', en: 'Hi' }, monthly_budget_micros: 12_500_000 })
    expect(aiBody({ ...f, budget: '' }, ['budget'])).toEqual({ monthly_budget_micros: null })
  })
  it('checks the turns and the budget', () => {
    expect(validateAi({ ...aiForm({}), max_turns: '51', budget: 'x' })).toEqual({ max_turns: true, budget: true })
    expect(validateAi(aiForm({}))).toEqual({})
  })
  it('turns an action on once', () => {
    expect(withAction(['products', 'order_status'], 'products', true)).toEqual(['order_status', 'products'])
    expect(withAction(['products'], 'products', false)).toEqual([])
  })
  it('groups the hand-off reasons, an unknown one under other', () => {
    expect(handoffGroups([{ reason: 'max_turns', count: 2 }, { reason: 'budget_reached', count: 3 }, { reason: 'new_reason', count: 9 }, { reason: 'no_answer', count: 0 }])).toEqual([{ group: 'other', count: 9 }, { group: 'limit', count: 5 }])
  })
  it('compares with the same number of days just before', () => {
    expect(periodBefore('2026-12-08', '2026-12-14')).toEqual({ from: '2026-12-01', to: '2026-12-07' })
    expect(periodBefore('2026-03-01', '2026-03-01')).toEqual({ from: '2026-02-28', to: '2026-02-28' })
  })
})
