import { describe, expect, it } from 'vitest'
import { repoint, rescore, riskWeights, signed, thresholdOk, weightOk } from '../../layers/settings/utils/risk'

const saved = riskWeights({ baseline: 20, refused_before: 25, delivered_before: -10, high_value: 15, address_incomplete: 15 })

describe('refusal risk (S15)', () => {
  it('counts a rule as often as before', () => {
    expect(repoint('refused_before', 50, 25, 30)).toBe(60)
    expect(repoint('delivered_before', -30, -10, -5)).toBe(-15)
  })
  it('keeps the half and the third of the rules that can count partly, as the server rounds them', () => {
    expect(repoint('high_value', 7, 15, 21)).toBe(10)
    expect(repoint('high_value', 15, 15, 21)).toBe(21)
    expect(repoint('address_incomplete', 5, 15, 20)).toBe(6)
  })
  it('gives the saved score with the saved rules, and clamps', () => {
    const reasons = [{ code: 'baseline', points: 20 }, { code: 'refused_before', points: 50 }, { code: 'delivered_before', points: -10 }]
    expect(rescore(reasons, saved, saved).score).toBe(60)
    expect(rescore(reasons, saved, { ...saved, refused_before: 50 }).score).toBe(100)
    expect(rescore(reasons, saved, { ...saved, baseline: -50, refused_before: 0 })).toMatchObject({ score: 0 })
  })
  it('a prepaid order keeps 30% of its score', () => {
    expect(rescore([{ code: 'baseline', points: 20 }, { code: 'prepaid', points: -14 }], saved, { ...saved, baseline: 40 }).score).toBe(12)
  })
  it('says which rules this order cannot answer for', () => {
    expect(rescore([{ code: 'baseline', points: 20 }], saved, { ...saved, late_night: 5 }).unknown).toEqual(['late_night'])
  })
  it('checks what is typed', () => {
    expect([weightOk(50), weightOk(51), weightOk(1.5), weightOk(Number.NaN), thresholdOk(0), thresholdOk(100)]).toEqual([true, false, false, false, false, true])
    expect([signed(5), signed(-5), signed(0)]).toEqual(['+5', '−5', '0'])
  })
})
