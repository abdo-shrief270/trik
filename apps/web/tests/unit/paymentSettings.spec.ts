import { describe, expect, it } from 'vitest'
import { depositBody, depositForm, offerBody, offerForm, percentToBasis, validateDeposit, validateOffer } from '../../layers/settings/utils/payments'

describe('deposits and the pay-now offer (S18)', () => {
  it('keeps a fixed deposit in minor units and a share in percent', () => {
    expect(depositBody(depositForm({ mode: 'fixed', value: 20050, methods: ['manual', 'link'], instructions: null, expiry_hours: 24 }))).toEqual({ mode: 'fixed', value: 20050, methods: ['manual', 'link'], instructions: null, expiry_hours: 24 })
    expect(depositBody(depositForm(null))).toMatchObject({ mode: 'percent', value: 20, methods: ['manual'] })
  })
  it('refuses a deposit of nothing or more than the order', () => {
    const f = depositForm(null)
    expect(validateDeposit({ ...f, percent: '101' })).toEqual({ percent: 'percent' })
    expect(validateDeposit({ ...f, mode: 'fixed', amount: '0' })).toEqual({ amount: 'money' })
  })
  it('sends the discount as basis points, at most half', () => {
    expect([percentToBasis('5'), percentToBasis('2.5'), percentToBasis('50'), percentToBasis('50.01'), percentToBasis('a')]).toEqual([500, 250, 5000, null, null])
    const f = offerForm({ prepaid: { enabled: true, on_confirm: false, discount_type: 'percent', discount_value: 250 }, link_hours: 24, language: 'ar' })
    expect(f.percent).toBe('2.5')
    expect(offerBody(f)).toEqual({ prepaid: { enabled: true, on_confirm: false, discount_type: 'percent', discount_value: 250 }, link_hours: 24, language: 'ar' })
    expect(validateOffer({ ...f, percent: '60' })).toEqual({ percent: 'half' })
  })
})
