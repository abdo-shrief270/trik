import { describe, expect, it } from 'vitest'
import { QUIET_MODULES, code128, code128Values } from '../../layers/orders/utils/barcode'
import { fitMm, labelIds, labelOf } from '../../layers/orders/utils/labels'

const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`

/** Reads the values back the way a scanner does: start set, switches, check digit, stop. */
function decode(values: number[]): string {
  const data = values.slice(0, -2)
  expect(values.at(-1)).toBe(106)
  expect(values.at(-2)).toBe(data.reduce((s, v, n) => s + v * Math.max(1, n), 0) % 103)
  let set = data[0] === 105 ? 'C' : 'B'
  let text = ''
  for (const v of data.slice(1)) {
    if (set === 'B' && v === 99) set = 'C'
    else if (set === 'C' && v === 100) set = 'B'
    else text += set === 'C' ? String(v).padStart(2, '0') : String.fromCharCode(v + 32)
  }
  return text
}

describe('Code 128', () => {
  it.each(['BST48210962', 'NX10451204', '1234', '12345', 'A1', 'MYL-7702-19', '48210962', 'x123456y', '7'])('%s reads back', (text) => {
    expect(decode(code128Values(text)!)).toBe(text)
  })
  it('matches the standard example, and uses the short form for digits', () => {
    // "PJJ123C": the published example starts in set A (check 54); in set B the start code is one higher, so 55
    expect(code128Values('PJJ123C')!.at(-2)).toBe(55)
    expect(code128Values('12345678')).toHaveLength(7)
  })
  it('keeps a quiet zone on both sides, and every symbol is 11 modules (the stop 13)', () => {
    const code = code128('BST48210962')!
    const symbols = code128Values('BST48210962')!.length
    expect(code.bars[0]![0]).toBe(QUIET_MODULES)
    expect(code.width).toBe((symbols - 1) * 11 + 13 + 2 * QUIET_MODULES)
    const last = code.bars.at(-1)!
    expect(code.width - (last[0] + last[1])).toBe(QUIET_MODULES)
  })
  it('refuses what it cannot encode instead of printing a wrong code', () => {
    for (const bad of ['', 'رقم', 'a\nb', 'x'.repeat(49)]) expect(code128(bad)).toBeNull()
    // encodable, but its bars would be under two dots of a thermal printer (checked with a decoder at 203 dpi)
    expect(code128('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789ABCD')).toBeNull()
    expect(code128('A1B2C3D4E5F6G7H8I9J0K1L2M3N4O5')).not.toBeNull()
    expect(code128('00340434292135100186')!.width).toBeLessThan(200)
  })
})

describe('labels', () => {
  it('takes valid order ids from the address, once each, at most 100', () => {
    expect(labelIds(`${id(1)},${id(2)},${id(1)},nope,../x`)).toEqual([id(1), id(2)])
    expect(labelIds(undefined)).toEqual([])
    expect(labelIds(Array.from({ length: 150 }, (_, i) => id(i)))).toHaveLength(100)
  })
  it('sets a long amount smaller instead of running it into the next cell', () => {
    expect(fitMm('EGP 850', 36, 6.6)).toBe(6.6)
    expect(fitMm('EGP 1,048.50', 36, 6.6)).toBe(4.84)
    expect(fitMm('EGP 125,048.50', 36, 6.6) * 14 * 0.62).toBeLessThanOrEqual(36.1)
    expect(fitMm('', 36, 6.6)).toBe(6.6)
  })
  it('prints what the courier needs', () => {
    const words = { building: 'Building', floor: 'Floor', apartment: 'Apartment' }
    const label = labelOf({ id: id(1), number: '#1048', payment_method: 'cod', cod_amount: { amount: 105000, currency: 'EGP' }, items: [{ quantity: 2 }, {}], customer: { name: 'Mona', phone: '2010' }, address: { area: 'Maadi', governorate: 'C', street: 'Street 9', building: '14', floor: '3', landmark: 'Near the mosque' }, delivery: { courier: 'Bosta', tracking_number: ' BST1 ' } }, words)
    expect(label).toMatchObject({ tracking: 'BST1', cod: true, pieces: 3, area: 'Maadi', lines: ['Building 14, Street 9, Floor 3', 'Near the mosque'] })
    expect(labelOf({ id: id(2), payment_method: 'prepaid', cod_amount: { amount: 0, currency: 'EGP' }, address: { raw: 'as written' } }, words)).toMatchObject({ tracking: null, cod: false, pieces: 1, lines: ['as written'] })
  })
})
