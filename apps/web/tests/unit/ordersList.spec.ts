import { describe, expect, it } from 'vitest'
import { branchChoices, courierChoices, exportErrorKey, looksLikePhone, noOrderFilters, orderFiltersFrom, orderFiltersOf, orderFiltersTo, orderSearchTerm, orderViewFilters, ordersQuery, regionChoices } from '../../layers/orders/utils/list'

const sees = { profit: true }
const BRANCH = '01900000-0000-7000-8000-00000000000a'
describe('the orders list\'s filters', () => {
  it('go to the address and come back the same', () => {
    const f = { ...noOrderFilters(), status: 'confirmed' as const, fix: true, payment: ['cod' as const], courier: ['Bosta', 'Mylerz'], source: ['chat' as const], governorate: ['C', 'none'], branch: BRANCH, from: '2026-12-01', to: '2026-12-02', profit: 'loss' as const }
    expect(orderFiltersFrom(orderFiltersTo(f))).toEqual(f)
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
  it('days that move go out by their name, picked dates as dates, never both', () => {
    expect(ordersQuery(orderFiltersFrom({ placed: 'today', from: '2026-12-01', to: '2026-12-02' }), null, sees)).toEqual({ placed: 'today' })
    expect(ordersQuery(orderFiltersFrom({ placed: 'tomorrow', from: '2026-12-01', to: '2026-12-02' }), null, sees)).toEqual({ placed_from: '2026-12-01', placed_to: '2026-12-02' })
  })
  it('a view keeps the filters without the search, today as "today", and opens as it was saved', () => {
    const f = { ...noOrderFilters(), status: 'confirming' as const, governorate: ['C', 'GZ'], from: '2026-12-21', to: '2026-12-27' }
    const saved = orderViewFilters(f, '2026-12-27', sees)
    expect(saved).toEqual({ status: 'confirming', governorate: 'C,GZ', placed: 'last_7_days' })
    expect(orderFiltersOf(saved)).toEqual({ ...f, placed: 'last_7_days', from: null, to: null })
    expect(orderFiltersOf({ needs_address_fix: true, payment: 'cod', placed_from: '2026-12-01', placed_to: '2026-12-02' })).toEqual({ ...noOrderFilters(), fix: true, payment: ['cod'], from: '2026-12-01', to: '2026-12-02' })
  })
  it('offers the regions with orders first, then every other, and "none" last', () => {
    const all = [{ value: 'ALX', label: 'Alexandria' }, { value: 'C', label: 'Cairo' }, { value: 'GZ', label: 'Giza' }]
    expect(regionChoices([{ code: 'GZ', count: 9 }, { code: 'none', count: 4 }, { code: 'C', count: 2 }, { code: 'SA-01', count: 1 }], all, [], 'None').map((r) => [r.value, r.label, r.count])).toEqual([
      ['GZ', 'Giza', 9], ['C', 'Cairo', 2], ['ALX', 'Alexandria', 0], ['none', 'None', 4],
    ]) // not SA-01: the list has no name for it, and where the Gulf is off the API refuses it
    expect(regionChoices([{ code: 'SA-01', count: 1 }], all, ['SA-01'], 'None')[0]).toEqual({ value: 'SA-01', label: 'SA-01', count: 1 }) // chosen: it can be taken off
    // the numbers not known, or not this list's: no numbers; a chosen region Trik has no name for here stays
    expect(regionChoices(null, all.slice(0, 1), ['AE-DU', 'none'], 'None')).toEqual([{ value: 'ALX', label: 'Alexandria' }, { value: 'AE-DU', label: 'AE-DU' }, { value: 'none', label: 'None' }])
    expect(regionChoices([{ code: null, count: 4 }, { code: 'C', count: 2 }], all, [], 'None', false).every((r) => r.count === undefined)).toBe(true)
  })
  it('one branch narrows the list, stays in a saved view, and is written one way', () => {
    const f = { ...noOrderFilters(), branch: BRANCH }
    expect(ordersQuery(f, null, sees)).toEqual({ branch_id: BRANCH })
    expect(orderFiltersOf(orderViewFilters(f, '2026-12-27', sees))).toEqual(f)
    expect(orderFiltersFrom({ branch: BRANCH.toUpperCase() }).branch).toBe(BRANCH)
    for (const branch of ['giza', '-'.repeat(36), [BRANCH, BRANCH]]) expect(orderFiltersFrom({ branch }).branch).toBeNull()
  })
  it('offers the branches by name, with no number until it is known', () => {
    const branches = [{ id: 'a', name: 'Alexandria' }, { id: 'b', name: 'Giza' }]
    expect(branchChoices([{ branch_id: 'b', count: 7 }], branches)).toEqual([{ value: 'a', label: 'Alexandria', count: 0 }, { value: 'b', label: 'Giza', count: 7 }])
    expect(branchChoices(undefined, branches).every((b) => !('count' in b))).toBe(true)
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
  it('has words for the refusals it knows', () => {
    expect(exportErrorKey('export-limit')).toBe('orders.export.errors.export-limit')
    expect(exportErrorKey('boom')).toBeNull()
  })
})
