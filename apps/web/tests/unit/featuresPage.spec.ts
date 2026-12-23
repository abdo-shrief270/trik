import { describe, expect, it } from 'vitest'
import { hiddenFromMe, parseFeatureDetails } from '../../app/utils/features'
import { featureLists } from '../../layers/settings/utils/featureLists'

const details = parseFeatureDetails({ items: [
  { feature: 'inbox', view: 'on' }, { feature: 'campaigns', view: 'on', can_hide: true, hidden_for_team: true }, { feature: 'outbox', view: 'on' },
  { feature: 'gulf', view: 'coming_soon' }, { feature: 'crm', view: 'coming_soon', expected_at: '2027-01-05T00:00:00Z' }, { feature: 'profit', view: 'locked', plan: 'pro' }, { feature: 'branches', view: 'locked', plan: 'growth' },
] })

describe('the features page (S30)', () => {
  it('makes three lists, and leaves out a feature without a name', () => {
    const l = featureLists(details, (id) => id !== 'outbox')
    expect(l.on.map((r) => r.id)).toEqual(['campaigns', 'inbox'])
    expect(l.soon.map((r) => r.id)).toEqual(['crm', 'gulf'])
    expect(l.locked.map((g) => [g.plan, g.rows.map((r) => r.id)])).toEqual([['Pro', ['profit']], ['Growth', ['branches']]])
  })
  it('hides a feature from everyone but owners', () => {
    expect(hiddenFromMe(details.campaigns, 'agent')).toBe(true)
    expect(hiddenFromMe(details.campaigns, 'owner')).toBe(false)
    expect(hiddenFromMe(details.campaigns, undefined)).toBe(true)
    expect(hiddenFromMe(details.inbox, 'agent')).toBe(false)
    expect(hiddenFromMe(undefined, 'agent')).toBe(false)
  })
})
