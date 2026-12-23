import { describe, expect, it } from 'vitest'
import { courierChoices, exportBuilding, exportErrorKey, looksLikePhone, noOrderFilters, orderFilterCount, orderFiltersFrom, orderFiltersTo, orderSearchTerm, ordersQuery } from '../../layers/orders/utils/list'

const sees = { profit: true }
describe('the orders list\'s filters', () => {
  it('go to the address and come back the same', () => {
    const f = { ...noOrderFilters(), status: 'confirmed' as const, fix: true, payment: ['cod' as const], courier: ['Bosta', 'Mylerz'], source: ['chat' as const], from: '2026-12-01', to: '2026-12-02', profit: 'loss' as const }
    expect(orderFiltersFrom(orderFiltersTo(f))).toEqual(f)
    expect(orderFilterCount(f)).toBe(6)
    expect(Object.values(orderFiltersTo(noOrderFilters())).every((v) => v === undefined)).toBe(true)
  })
  it('leaves out what is malformed', () => {
    expect(orderFiltersFrom({ status: 'nope', pay: 'cod,gold', courier: `x,${'y'.repeat(61)}`, src: ['chat'], from: '2026-12-09', to: '2026-12-01', profit: '1' })).toEqual({ ...noOrderFilters(), payment: ['cod'], courier: ['x'] })
    expect(orderFiltersFrom({ from: '2026-12-01' })).toEqual(noOrderFilters()) // the date chip shows both days or none
    expect(orderFiltersFrom({ courier: Array.from({ length: 14 }, (_, i) => `c${i}`).join(',') }).courier).toHaveLength(10)
  })
  it('asks the API only for what narrows, and never for a profit this person may not see', () => {
    expect(ordersQuery(noOrderFilters(), null, sees)).toEqual({})
    expect(ordersQuery({ ...noOrderFilters(), payment: ['cod', 'prepaid', 'deposit'], profit: 'loss' }, 'mona', { profit: false })).toEqual({ q: 'mona' })
    expect(ordersQuery({ ...noOrderFilters(), payment: ['cod', 'deposit'], from: '2026-12-01', profit: 'loss' }, null, sees)).toEqual({ payment: 'cod,deposit', placed_from: '2026-12-01', profit: 'loss' })
  })
  it('reads a search as it is typed', () => {
    expect(orderSearchTerm(' ١٠٤٨ ')).toBe('1048')
    expect(orderSearchTerm('m')).toBeNull()
    expect(orderSearchTerm(null)).toBeNull()
    expect([looksLikePhone('+20 100 111'), looksLikePhone('1048'), looksLikePhone('mona 123456'), looksLikePhone(null)]).toEqual([true, false, false, false])
  })
  it('offers the busiest couriers and always the chosen ones', () => {
    const counts = [{ courier: 'Bosta', count: 9 }, { courier: 'A,B', count: 5 }, { courier: 'Mylerz', count: 2 }]
    expect(courierChoices(counts, ['Mylerz', 'Gone'], 1)).toEqual([{ value: 'Bosta', label: 'Bosta', count: 9 }, { value: 'Mylerz', label: 'Mylerz', count: 2 }, { value: 'Gone', label: 'Gone' }])
    expect(courierChoices(undefined, [])).toEqual([])
  })
  it('knows an export still being built, and has words for the refusals it knows', () => {
    expect(['queued', 'running', 'ready', 'failed'].map(exportBuilding)).toEqual([true, true, false, false])
    expect(exportErrorKey('export-limit')).toBe('orders.export.errors.export-limit')
    expect(exportErrorKey('boom')).toBeNull()
  })
})
