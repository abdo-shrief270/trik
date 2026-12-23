import { describe, expect, it } from 'vitest'
import { changedFields, cloneDraft, countChanges, countNested, maskSecret, mergeDraft, onlyChanges, sameValue } from '../../layers/settings/utils/settingsForm'

describe('settings form drafts', () => {
  it('compares by content, whatever the key order (jsonb answers)', () => {
    expect(sameValue({ a: 1, b: [1, { c: 2 }] }, { b: [1, { c: 2 }], a: 1 })).toBe(true)
    expect(sameValue({ a: 1 }, { a: 1, b: undefined })).toBe(true)
    expect(sameValue([1, 2], [2, 1])).toBe(false)
    expect(sameValue(null, undefined)).toBe(false)
    expect(sameValue('1', 1)).toBe(false)
    expect(sameValue(Number.NaN, Number.NaN)).toBe(true)
    expect(sameValue([], {})).toBe(false)
  })

  it('counts the fields inside a group on their own', () => {
    expect(countNested({ a: 1, hours: { on: true, days: [1] } }, { a: 2, hours: { on: false, days: [1, 2] } })).toBe(3)
    expect(countNested({ hours: { on: true } }, { hours: { on: true } })).toBe(0)
  })

  it('counts the changed fields and names them', () => {
    const saved = { name: 'Nadine', locale: 'en', hours: { mon: [{ from: '09:00', to: '18:00' }] } }
    const draft = cloneDraft(saved)
    expect(countChanges(saved, draft)).toBe(0)
    draft.name = 'Nadine F.'
    draft.hours.mon[0]!.to = '17:00'
    expect(changedFields(saved, draft)).toEqual(['name', 'hours'])
    expect(saved.hours.mon[0]!.to).toBe('18:00') // the draft is a copy
    expect(onlyChanges(saved, draft)).toEqual({ name: 'Nadine F.', hours: { mon: [{ from: '09:00', to: '17:00' }] } })
    draft.name = 'Nadine'
    draft.hours.mon[0]!.to = '18:00'
    expect(countChanges(saved, draft)).toBe(0)
  })

  it('takes a newer answer without losing what was typed or writing back what was not touched', () => {
    const before = { name: 'A', zone: 'Cairo', hours: { from: 9, to: 17 } }
    const draft = { ...cloneDraft(before), name: 'typed' }
    const merged = mergeDraft(before, draft, { name: 'B', zone: 'Riyadh', hours: { from: 10, to: 18 } })
    expect(merged).toEqual({ name: 'typed', zone: 'Riyadh', hours: { from: 10, to: 18 } })
    // what a PATCH would then send: only the field this person changed
    expect(onlyChanges({ name: 'B', zone: 'Riyadh', hours: { from: 10, to: 18 } }, merged)).toEqual({ name: 'typed' })
  })

  it('has nothing to count before the answer arrives', () => {
    expect(countChanges(null, { a: 1 })).toBe(0)
    expect(countChanges({ a: 1 }, null)).toBe(0)
  })

  it('masks a secret that stays on screen', () => {
    expect(maskSecret('trk_live_abcdefghijklmnop')).toBe('trk_••••••••mnop')
    expect(maskSecret('short')).not.toContain('short')
  })
})
