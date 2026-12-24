import { describe, expect, it } from 'vitest'
import { firstAndMore, grouped, hostOf, ipLines, keyBody, keyForm, usageTable, validateKey } from '../../layers/settings/utils/developers'

describe('API keys and webhooks (S28)', () => {
  it('groups scopes and events by what they are about', () => {
    expect(grouped(['contacts:read', 'contacts.pii', 'orders:read'])).toEqual([{ group: 'contacts', names: ['contacts:read', 'contacts.pii'] }, { group: 'orders', names: ['orders:read'] }])
    expect(firstAndMore(['a', 'b', 'c'])).toEqual({ first: 'a', more: 2 })
    expect(firstAndMore([])).toEqual({ first: '—', more: 0 })
  })
  it('needs a name and a scope, and checks the limits', () => {
    expect(validateKey(keyForm(null))).toEqual({ name: true, scopes: true })
    expect(validateKey({ ...keyForm(null), name: 'x', scopes: ['orders:read'], ips: '203.0.113.0/24\n2001:db8::1', perMinute: '1201' })).toEqual({ perMinute: true })
    expect(validateKey({ ...keyForm(null), name: 'x', scopes: ['orders:read'], ips: 'shop.com' })).toEqual({ ips: true })
  })
  it('empty limits are none', () => {
    expect(keyBody({ ...keyForm(null), name: ' x ', scopes: ['orders:read'] })).toEqual({ name: 'x', scopes: ['orders:read'], ip_allowlist: null, rate_limit_per_minute: null, monthly_quota: null })
    expect(ipLines('1.1.1.1, 1.1.1.1\n\n2.2.2.2')).toEqual(['1.1.1.1', '2.2.2.2'])
    expect(hostOf('https://a.example/x')).toBe('a.example')
  })
  it('lays usage out by month, the busiest key first', () => {
    const t = usageTable([{ key_id: 'a', name: 'A', month: '2026-11', requests: 9 }, { key_id: 'b', name: null, prefix: 'trk', month: '2026-12', requests: 5 }, { key_id: 'a', name: 'A', month: '2026-12', requests: 1 }])
    expect(t.months).toEqual(['2026-11', '2026-12'])
    expect(t.keys.map((k) => [k.name, k.counts['2026-12']])).toEqual([['trk', 5], ['A', 1]])
  })
})
