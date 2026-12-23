import { describe, expect, it } from 'vitest'
import { dayOf, discountBody, discountForm, discountPatch, discountState, endOfDay, startOfDay, validateDiscount, type Discount } from '../../layers/settings/utils/selling'

const base = { id: '1', code: 'WELCOME10', name: 'Welcome', kind: 'percent', value: 10, used_count: 0, automatic: false, active: true, archived: false, starts_at: '2026-12-01T10:30:00.000Z', ends_at: null } as unknown as Discount

describe('discounts (S19)', () => {
  it('needs a name, a good code and an amount', () => {
    const f = discountForm(null)
    expect(validateDiscount(f)).toEqual({ name: 'required', code: 'code' })
    expect(validateDiscount({ ...f, name: 'x', automatic: true, kind: 'fixed' })).toEqual({ amount: 'money' })
    expect(validateDiscount({ ...f, name: 'x', code: 'OK1', percent: '101', uses: '0', starts: '2026-12-02', ends: '2026-12-01' })).toEqual({ percent: 'percent', uses: 'count', ends: 'dates' })
  })
  it('sends a code in capitals, and none for an automatic one', () => {
    expect(discountBody({ ...discountForm(null), name: 'x', code: 'eid50' }, null).code).toBe('EID50')
    expect(discountBody({ ...discountForm(null), name: 'x', code: 'eid50', automatic: true }, null).code).toBeNull()
  })
  it('keeps the saved moment of a day nobody changed', () => {
    expect(discountBody(discountForm(base), base).starts_at).toBe(base.starts_at)
    expect(dayOf(startOfDay('2026-12-05'))).toBe('2026-12-05')
    expect(dayOf(endOfDay('2026-12-05'))).toBe('2026-12-05')
  })
  it('does not send the code and kind of a used one', () => {
    expect(discountPatch(discountForm(base), base)).toHaveProperty('code')
    const used = { ...base, used_count: 3 }
    expect(discountPatch(discountForm(used), used)).not.toHaveProperty('code')
    expect(discountPatch(discountForm(used), used)).not.toHaveProperty('kind')
  })
  it('sends the on/off state only when it was changed in the form (the list has a switch of its own)', () => {
    const f = discountForm(base)
    expect(discountPatch({ ...f, name: 'New name' }, base)).not.toHaveProperty('active')
    expect(discountPatch({ ...f, active: !base.active }, base)).toMatchObject({ active: !base.active })
  })
  it('knows where it stands today', () => {
    const now = Date.parse('2026-12-20T00:00:00Z')
    expect(discountState(base, now)).toBe('on')
    expect(discountState({ ...base, active: false }, now)).toBe('off')
    expect(discountState({ ...base, starts_at: '2026-12-31T00:00:00Z' }, now)).toBe('scheduled')
    expect(discountState({ ...base, ends_at: '2026-12-19T00:00:00Z' }, now)).toBe('ended')
    expect(discountState({ ...base, usage_limit: 3, used_count: 3 }, now)).toBe('used_up')
    expect(discountState({ ...base, archived: true }, now)).toBe('archived')
  })
})
