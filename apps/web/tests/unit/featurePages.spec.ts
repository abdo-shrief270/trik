import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import type { FeatureDetail } from '../../app/utils/features'
import {
  CAMPAIGN_SAMPLE, dismissTip, featurePage, featurePageKind, findPlan, LOCKED_SIDE, NAMED_FEATURES, planLimits, sinceDay, tipDismissed, tipPlace, whatsNew,
  type PlanLike,
} from '../../layers/onboarding/utils/featurePages'

const get = (o: unknown, path: string): unknown => path.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), o)
const both = (key: string) => {
  for (const [lang, l] of [['ar', ar], ['en', en]] as const) expect(get(l, key), `${lang}: ${key}`).toBeTypeOf('string')
}
const plan = (key: string, over: Partial<PlanLike> = {}): PlanLike => ({ key, name: key[0]!.toUpperCase() + key.slice(1), currency: 'EGP', monthly_price: 49900, included_orders: 300, seats: 1, numbers: 1, daily_broadcast_limit: 1000, ...over })
const detail = (over: Partial<FeatureDetail> = {}): FeatureDetail => ({
  view: 'on', plan: null, planNames: null, newSince: null, seen: true, expected: null, badge: null, until: null, notify: false, upgradeRequested: false, hiddenForTeam: false, canHide: false, ...over,
})

describe('which page a feature shows (M9)', () => {
  it('follows its state, and "turned off a moment ago" wins', () => {
    expect(featurePageKind('locked', false)).toBe('locked')
    expect(featurePageKind('coming_soon', false)).toBe('soon')
    expect(featurePageKind('hidden', false)).toBe('hidden')
    expect(featurePageKind('on', false)).toBe('on')
    for (const v of ['locked', 'coming_soon', 'hidden'] as const) expect(featurePageKind(v, true)).toBe('turned-off')
  })

  it('has its own words for Campaigns and Automations, and general ones for the rest', () => {
    expect(featurePage('campaigns')).toMatchObject({ story: 'campaigns', to: '/campaigns' })
    expect(featurePage('automations')).toMatchObject({ story: 'automations', to: '/automations' })
    expect(featurePage('something_new')).toMatchObject({ story: 'general', to: null, name: null })
    for (const f of NAMED_FEATURES) both(`featurePage.names.${f}`)
    for (const story of ['campaigns', 'automations'] as const) {
      for (const k of ['headline', 'lead', 'action', 'sideNote', `side.${LOCKED_SIDE[story].title}`, ...LOCKED_SIDE[story].items.map((i) => `side.${i}`)]) both(`featurePage.stories.${story}.${k}`)
      for (const n of ['1', '2', '3']) for (const k of ['title', 'body']) both(`featurePage.stories.${story}.points.${n}.${k}`)
    }
    for (const row of CAMPAIGN_SAMPLE) for (const k of ['', 'Sub', 'Status']) both(`featurePage.stories.campaigns.sample.${row.key}${k}`)
  })
})

describe('the plan that unlocks a feature (W60)', () => {
  const plans = [plan('starter'), plan('growth', { names: { ar: 'نمو', en: 'Growth' }, included_orders: 1500, seats: 5, numbers: 2, daily_broadcast_limit: 10_000 })]

  it('matches the API\'s plan by key or by name, and guesses nothing', () => {
    expect(findPlan(plans, 'growth')?.key).toBe('growth')
    expect(findPlan(plans, 'Growth')?.key).toBe('growth')
    expect(findPlan(plans, 'نمو')?.key).toBe('growth')
    expect(findPlan(plans, 'scale')).toBeNull()
    expect(findPlan(null, 'growth')).toBeNull()
    expect(findPlan(plans, null)).toBeNull()
  })

  it('lists its limits, with today\'s value only where it changes', () => {
    expect(planLimits(plans[1]!, plans[0]!)).toEqual([
      { id: 'broadcast', value: 10_000, today: 1000 }, { id: 'orders', value: 1500, today: 300 }, { id: 'seats', value: 5, today: 1 }, { id: 'numbers', value: 2, today: 1 },
    ])
    expect(planLimits(plans[1]!, plans[1]!).every((l) => l.today === null)).toBe(true)
    expect(planLimits(plan('x', { daily_broadcast_limit: 0 }), null).map((l) => l.id)).toEqual(['orders', 'seats', 'numbers'])
    for (const id of ['broadcast', 'orders', 'seats', 'numbers', 'today']) both(`featurePage.locked.limits.${id}`)
  })
})

describe('what was just turned on (W61)', () => {
  const NOW = Date.parse('2026-12-23T10:00:00Z')

  it('lists only dated features that are on, newest first', () => {
    const items = whatsNew({
      deposits: detail({ newSince: '2026-12-20T09:00:00Z' }), automations: detail({ newSince: '2026-12-23T08:00:00Z', seen: false }), campaigns: detail({ view: 'locked', newSince: '2026-12-22T08:00:00Z' }),
      reports: detail(), risk: detail({ newSince: 'not a date' }), upsell: detail({ newSince: '2027-01-02T00:00:00Z' }),
    }, NOW)
    expect(items.map((i) => [i.feature, i.unread])).toEqual([['automations', true], ['deposits', false]])
    expect(whatsNew({ a: detail({ newSince: '2026-12-01T00:00:00Z' }), b: detail({ newSince: '2026-12-02T00:00:00Z' }) }, NOW, 1)).toHaveLength(1)
  })

  it('dates an entry by calendar day', () => {
    const now = new Date(2026, 11, 23, 0, 30)
    expect(sinceDay(new Date(2026, 11, 23, 0, 5).toISOString(), now)).toBe('today')
    expect(sinceDay(new Date(2026, 11, 22, 23, 50).toISOString(), now)).toBe('yesterday')
    expect(sinceDay(new Date(2026, 11, 20, 12, 0).toISOString(), now)).toBe('date')
  })

  it('remembers "Got it" per person and feature, and survives blocked storage', () => {
    const m = new Map<string, string>()
    const store = { getItem: (k: string) => m.get(k) ?? null, setItem: (k: string, v: string) => void m.set(k, v) }
    dismissTip(store, 'u1', 'automations')
    expect(tipDismissed(store, 'u1', 'automations')).toBe(true)
    expect(tipDismissed(store, 'u2', 'automations')).toBe(false)
    expect(tipDismissed(store, 'u1', 'campaigns')).toBe(false)
    const blocked = { getItem: () => { throw new Error('blocked') }, setItem: () => { throw new Error('blocked') } }
    expect(() => dismissTip(blocked, 'u1', 'automations')).not.toThrow()
    expect(tipDismissed(blocked, 'u1', 'automations')).toBe(false)
  })

  it('puts the tip beside its menu item, mirrored in Arabic, always inside the window', () => {
    const view = { width: 1440, height: 900 }
    expect(tipPlace({ top: 334, bottom: 374, left: 10, right: 50 }, view, false)).toEqual({ top: 326, inlineStart: 56 })
    expect(tipPlace({ top: 334, bottom: 374, left: 1390, right: 1430 }, view, true)).toEqual({ top: 326, inlineStart: 56 })
    expect(tipPlace({ top: 880, bottom: 899, left: 10, right: 50 }, view, false)?.top).toBe(760)
    expect(tipPlace(null, view, false)).toBeNull()
    expect(tipPlace({ top: -60, bottom: -20, left: 10, right: 50 }, view, false)).toBeNull()
  })
})
