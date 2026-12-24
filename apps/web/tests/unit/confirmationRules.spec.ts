import { describe, expect, it } from 'vitest'
import { quietHours, quietParts, rulesFlow, rulesForm, scoreValue, withCurrent, type ConfirmationSettings } from '../../layers/confirmations/utils/rules'
import { previewFromComponents } from '../../layers/settings/utils/whatsappTemplates'

const form = (over: Partial<ConfirmationSettings> = {}) => rulesForm({ enabled: true, ...over } as ConfirmationSettings)

describe('confirmation rules (S14)', () => {
  it('fills the sections the API left out, and leaves the deposit to Payments', () => {
    const f = form({ deposits: { mode: 'percent', value: 20 } } as never)
    expect(f.deposits).toBeUndefined()
    expect(f.calls).toEqual({ retry_minutes: 30, max_attempts: 3, team_id: null })
    expect(f.ladder.stop_on_reply).toBe(true)
  })
  it('reads quiet hours both ways; half a period is none', () => {
    expect(quietHours('22:00', '09:00')).toBe('22:00-09:00')
    expect(quietHours('22:00', '')).toBeNull()
    expect(quietParts('22:00-09:00')).toEqual(['22:00', '09:00'])
    expect(quietParts(null)).toEqual(['', ''])
  })
  it('keeps a score from 1 to 100, and empty is off', () => {
    expect([scoreValue(''), scoreValue('0'), scoreValue('60'), scoreValue('400'), scoreValue(null)]).toEqual([null, 1, 60, 100, null])
  })
  it('offers a saved value that is not one of the usual ones', () => {
    expect(withCurrent([15, 30, 60], 45)).toEqual([15, 30, 45, 60])
    expect(withCurrent([15, 30], 15)).toEqual([15, 30])
  })
  it('tells the path of an order by bands of risk', () => {
    const f = form({ max_reminders: 1, risk_actions: { deposit_at: 60, call_at: 80, hold_at: null } })
    expect(rulesFlow(f, { risk: true, checks: false }).map((s) => [s.id, s.from, s.to])).toEqual([['message', undefined, 60], ['deposit', 60, 79], ['call', 80, undefined], ['reminder', undefined, undefined], ['escalate', undefined, undefined]])
    expect(rulesFlow(f, { risk: false, checks: false })[0]).toEqual({ id: 'message', tone: 'info' })
  })
  it('a stronger action at a lower score hides the weaker one', () => {
    const f = form({ max_reminders: 0, risk_actions: { deposit_at: 70, call_at: 60, hold_at: 60 } })
    expect(rulesFlow(f, { risk: true, checks: false }).map((s) => s.id)).toEqual(['message', 'hold', 'escalate'])
  })
})

describe('a template from Meta\'s components', () => {
  it('fills the examples and keeps the buttons it knows', () => {
    const p = previewFromComponents([{ type: 'BODY', text: 'Hi {{1}}, order {{2}}', example: { body_text: [['Mona', '1048']] } }, { type: 'BUTTONS', buttons: [{ type: 'QUICK_REPLY', text: 'Confirm' }, { type: 'NEW_KIND', text: '?' }, null] }], 'en')
    expect(p.body.map((x) => x.text).join('')).toBe('Hi Mona, order 1048')
    expect(p.buttons).toEqual([{ type: 'quick_reply', text: 'Confirm' }])
    expect(p.header).toBeNull()
  })
  it('stands anything malformed', () => {
    expect(previewFromComponents([null, 'x', { type: 'BODY' }], 'ar')).toMatchObject({ dir: 'rtl', body: [], buttons: [] })
    expect(previewFromComponents(undefined, 'ar').body).toEqual([])
  })
})
