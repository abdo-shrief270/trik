import { describe, expect, it } from 'vitest'
import { isShopperPath, outsideUrl, PAY_TOKEN, payView, TRACK_TOKEN, trackHead, trackSteps } from '../../app/utils/shopper'

const at = '2026-12-19T12:05:00+00:00'

describe('the pages a shop\'s customer opens', () => {
  it('knows its own addresses only (the session is left alone on them)', () => {
    expect(isShopperPath('/pay/abc')).toBe(true)
    expect(isShopperPath('/track/abc/')).toBe(true)
    for (const p of ['/', '/pay', '/pay/', '/pay/a/b', '/orders/pay/x', '/tracking/x', '/settings/pay/x']) expect(isShopperPath(p), p).toBe(false)
  })

  it('asks the API only for tokens it could have made', () => {
    expect(PAY_TOKEN.test('a'.repeat(40))).toBe(true)
    expect(TRACK_TOKEN.test(`${'a'.repeat(57)}-_`)).toBe(true)
    for (const t of ['a'.repeat(39), 'a'.repeat(41), `${'a'.repeat(38)}..`, `${'a'.repeat(39)}/`, '']) expect(PAY_TOKEN.test(t), t).toBe(false)
  })

  it('links only to https addresses', () => {
    expect(outsideUrl('https://accept.paymob.example/pay?x=1')).toBe('https://accept.paymob.example/pay?x=1')
    expect(outsideUrl('http://localhost:8080/v1/pay/link/x')).toBe('http://localhost:8080/v1/pay/link/x')
    for (const u of ['javascript:alert(1)', 'data:text/html,x', 'http://shop.example', '//evil.example', '/orders', 'https://trik.chat@evil.example/', 'nonsense', '', null, undefined]) expect(outsideUrl(u), String(u)).toBeNull()
  })

  it('an open link past its time is expired; every other state stays', () => {
    const now = Date.parse(at)
    expect(payView({ status: 'open', expires_at: '2026-12-19T12:05:01Z' }, now)).toBe('open')
    expect(payView({ status: 'open', expires_at: at }, now)).toBe('expired')
    expect(payView({ status: 'paid', expires_at: '2020-01-01T00:00:00Z' }, now)).toBe('paid')
  })

  it('the last step reached is the current one; one before it without a time still counts as done', () => {
    const steps = trackSteps([{ key: 'placed', at }, { key: 'confirmed', at }, { key: 'shipped', at: null }, { key: 'out_for_delivery', at }, { key: 'delivered', at: null }])
    expect(steps.map((s) => s.state)).toEqual(['done', 'done', 'done', 'current', 'next'])
    expect(trackHead({ status: 'shipped', delivery_status: 'out_for_delivery' }, steps)).toBe('out_for_delivery')
    expect(trackHead({ status: 'shipped', delivery_status: 'failed_attempt' }, steps)).toBe('failed_attempt')
  })

  it('a finished order has no current step, and an old failed attempt does not come back', () => {
    const steps = trackSteps([{ key: 'placed', at }, { key: 'delivered', at }])
    expect(steps.map((s) => s.state)).toEqual(['done', 'done'])
    expect(trackHead({ status: 'delivered', delivery_status: 'failed_attempt' }, steps)).toBe('delivered')
    expect(trackHead({ status: 'cancelled', delivery_status: null }, trackSteps([{ key: 'placed', at }, { key: 'cancelled', at }]))).toBe('cancelled')
    expect(trackHead({ status: 'new', delivery_status: null }, [])).toBe('placed')
  })
})
