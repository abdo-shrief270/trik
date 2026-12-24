import { describe, expect, it } from 'vitest'
import { costsBody, costsForm, costsProblems, inEffect, rateOk, shortRate, textToBps } from '../../layers/settings/utils/profitCosts'

describe('product costs and profit (S22)', () => {
  it('keeps "not set" apart from zero', () => {
    const saved = { currency: 'EGP', shipping_cost: 5500, return_cost: null, cod_fee_bps: 100, cod_fee_fixed: 0, payment_fee_bps: 275, include_message_costs: true }
    const { currency: _c, ...body } = saved
    expect(costsForm(saved)).toMatchObject({ shipping: '55', returns: '', codFixed: '0', payment: '2.75' })
    expect(costsBody(costsForm(saved))).toEqual(body)
  })
  it('names what is not an amount or a percentage', () => {
    expect(costsProblems({ shipping: 'x', returns: '', codPercent: '101', codFixed: '5', payment: '2.755', messages: true })).toEqual({ shipping: 'money', codPercent: 'percent', payment: 'percent' })
    expect([textToBps(''), textToBps('0'), textToBps('100')]).toEqual([null, 0, 10000])
  })
  it('reads exchange rates as text, never as a float', () => {
    expect([rateOk('50.25'), rateOk('0'), rateOk('1.1234567'), rateOk('-1')]).toEqual([true, false, false, false])
    expect([shortRate('50.000000'), shortRate('13.300000'), shortRate('50')]).toEqual(['50', '13.3', '50'])
  })
  it('the newest row that already started counts', () => {
    const rows = [{ sku: 'A', effective_from: '2027-01-01' }, { sku: 'A', effective_from: '2026-12-01' }, { sku: 'A', effective_from: '2026-10-01' }, { sku: 'B', effective_from: '2027-01-01' }]
    expect([...inEffect(rows, (r) => r.sku, '2026-12-23')]).toEqual([rows[1]])
  })
})
