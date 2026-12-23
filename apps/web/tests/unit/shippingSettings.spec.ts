import { describe, expect, it } from 'vitest'
import { feePerDelivery, gramsToKg, isOpenCredential, kgToGrams, missingCredentials, rateBody, rateForm, scoreTone, sortRates, updatesBody, updatesForm, validateRate } from '../../layers/settings/utils/shipping'

describe('delivery rates (S16)', () => {
  it('reads kilograms, never more than a tonne', () => {
    expect([kgToGrams('1.5'), kgToGrams('0,25'), kgToGrams('1000'), kgToGrams('1000.5'), kgToGrams('x'), kgToGrams('')]).toEqual([1500, 250, 1_000_000, null, null, null])
    expect(gramsToKg(1500)).toBe('1.5')
  })
  it('checks a rate and sends minor units', () => {
    const f = { ...rateForm(null), fee: '55.50', freeOver: '1,000', minDays: '0', maxDays: '1' }
    expect(validateRate(f)).toEqual({})
    expect(rateBody(f)).toMatchObject({ governorate: null, district: null, name: null, base_fee: 5550, included_grams: 1000, per_kg_fee: 0, free_over: 100000, min_days: 0, max_days: 1 })
    expect(validateRate({ ...f, fee: '', includedKg: 'a', minDays: '3' })).toEqual({ fee: 'money', includedKg: 'weight', maxDays: 'daysOrder' })
    expect(rateBody({ ...f, governorate: '', district: 'C.maadi' }).district).toBeNull()
  })
  it('puts a governorate before its districts and everywhere else last', () => {
    const rate = (governorate: string | null, district: string | null) => ({ governorate, district, name: null })
    expect(sortRates([rate(null, null), rate('C', 'C.x'), rate('C', null), rate('ALX', null)], (r) => r.district ?? r.governorate ?? '').map((r) => r.district ?? r.governorate)).toEqual(['ALX', 'C', 'C.x', null])
  })
})

describe('updates and couriers (S17)', () => {
  it('keeps the rescue beside the updates', () => {
    const f = updatesForm({ rescue: { enabled: true, template_name: 'x', days: 2 } } as never)
    expect(updatesBody(f).rescue).toEqual({ enabled: true, template_name: 'x', days: 2 })
    expect(updatesBody(updatesForm(null)).rescue).toEqual({ enabled: false, template_name: null, days: 3 })
  })
  it('hides every credential that is a secret', () => {
    expect(['api_key', 'secret_key', 'hmac_secret'].some(isOpenCredential)).toBe(false)
    expect(['business_location_id', 'integration_id', 'public_key'].every(isOpenCredential)).toBe(true)
    expect(missingCredentials(['a', 'b'], { a: ' ', b: 'x' })).toEqual(['a'])
  })
  it('shows a score and a fee only when there is one', () => {
    expect([scoreTone(88), scoreTone(71), scoreTone(58), scoreTone(null)]).toEqual(['ok', 'warn', 'bad', 'mute'])
    expect(feePerDelivery({ fees: 10000, delivered: 3, refused: 1 })).toBe(2500)
    expect(feePerDelivery({ fees: 0, delivered: 3, refused: 1 })).toBeNull()
  })
})
