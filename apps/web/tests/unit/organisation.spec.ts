import { describe, expect, it } from 'vitest'
import { brandRows, dueTotals, isUuid, mayManageOrgMember, transferErrorKey } from '../../layers/settings/utils/organisation'
import { catalogAreas, grantsInclude, peopleByRole } from '../../layers/settings/utils/team'
import { canImport, returnNotice } from '../../layers/settings/utils/stores'

describe('organisation (S6)', () => {
  it('joins what this person may see of each brand', () => {
    const rows = brandRows([{ id: 'a', name: 'A', role: 'owner' }], [{ workspace: { id: 'b', name: 'B' } }], [{ workspace_id: 'a', name: 'A' }])
    expect(rows.map((r) => [r.id, r.role, !!r.billing, !!r.report])).toEqual([['a', 'owner', false, true], ['b', null, true, false]])
  })
  it('never adds two currencies together', () => {
    expect(dueTotals([{ amount_due: 100, currency: 'EGP' }, { amount_due: 50, currency: 'EGP' }, { amount_due: 9, currency: 'EGP', amounts_due: { SAR: 7 } }])).toEqual([{ currency: 'EGP', amount: 150 }, { currency: 'SAR', amount: 7 }])
  })
  it('nobody changes their own role, and an owner only by an owner', () => {
    expect(mayManageOrgMember({ id: '1', role: 'owner' }, { user_id: '1', role: 'owner' })).toBe(false)
    expect(mayManageOrgMember({ id: '1', role: 'admin' }, { user_id: '2', role: 'owner' })).toBe(false)
    expect(mayManageOrgMember({ id: '1', role: 'owner' }, { user_id: '2', role: 'owner' })).toBe(true)
  })
  it('has words for the known refusals only', () => {
    expect(transferErrorKey('transfer-expired')).toBe('settingsUi.org.transferErrors.transfer-expired')
    expect(transferErrorKey('teapot')).toBeNull()
    expect(isUuid('01234567-89ab-cdef-0123-456789abcdef')).toBe(true)
    expect(isUuid('nope')).toBe(false)
  })
})

describe('roles (S4)', () => {
  it('reads wildcards and exclusions', () => {
    expect(grantsInclude(['*', '!billing.*'], 'orders.orders.view')).toBe(true)
    expect(grantsInclude(['*', '!billing.*'], 'billing.invoices.view')).toBe(false)
    expect(grantsInclude(['orders.*'], 'ordersx.a')).toBe(false)
  })
  it('groups the catalogue in the order of the areas, unknown ones last', () => {
    expect(catalogAreas([{ permissions: [{ key: 'zeta.a.b' }, { key: 'orders.orders.view' }, { key: 'inbox.x.y' }] }]).map((a) => a.area)).toEqual(['inbox', 'orders', 'zeta'])
  })
  it('counts people per role, custom roles by their own id', () => {
    const count = peopleByRole([{ role: 'agent', custom_role: null }, { role: 'agent', custom_role: null }, { role: 'custom', custom_role: { id: 'r1' } }])
    expect(Object.values(count).sort()).toEqual([1, 2])
  })
})

describe('stores (S10)', () => {
  it('reads past orders again only where the store can', () => {
    expect(canImport({ platform: 'shopify', capabilities: ['backfill'] })).toBe(true)
    expect(canImport({ platform: 'sheets', capabilities: [], sheet: { id: 1 } })).toBe(true)
    expect(canImport({ platform: 'custom', capabilities: [] })).toBe(false)
  })
  it('knows a merchant who came from the Shopify admin, and nothing that only looks like a shop', () => {
    expect(returnNotice({ shopify: 'open', shop: 'laila.myshopify.com', notice: 'shopify-opened' })).toEqual({ kind: 'opened', shop: 'laila.myshopify.com' })
    expect(returnNotice({ shop: 'evil.example/x.myshopify.com', notice: 'shopify-opened' })).toBeNull()
  })
})
