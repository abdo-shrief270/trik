import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { toProblem } from '../../app/utils/admin'
import { PLAN_FIELDS, annualPrice, planChanges, planDiff, planErrorKey, planFieldText, planForm, type AdminPlan } from '../../app/utils/plans'
import { hasEasternDigits } from '../../../web/layers/ui/utils/format'

type Tree = { [k: string]: string | Tree }
const at = (tree: Tree, path: string): unknown => path.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Tree)[k] : undefined), tree)
const plain = (text: string) => text.replace(/\u00a0/g, ' ')

const growth = (over: Partial<AdminPlan> = {}): AdminPlan => ({
  key: 'growth', name: 'Growth', names: { ar: 'النمو', en: 'Growth' }, currency: 'EGP', monthly_price: 149_900, annual_price: 1_528_980,
  annual_discount_percent: 15, included_orders: 1_500, overage_price: 100, seats: 5, numbers: 2, daily_broadcast_limit: 50_000,
  active: true, sort_order: 20, version: 1, updated_at: '2026-12-14T10:00:00Z', updated_by: null, ...over,
})

describe('plans: the edit form', () => {
  it('starts from the plan, money as EGP text', () => {
    const f = planForm(growth())
    expect(f).toMatchObject({ name_ar: 'النمو', name_en: 'Growth', monthly_price: '1499', overage_price: '1', included_orders: '1500', daily_broadcast_limit: '50000', active: true, reason: '' })
  })

  it('sends only what changed, in piastres, with the reason', () => {
    const f = { ...planForm(growth()), monthly_price: '1,599.50', daily_broadcast_limit: '٦٠٠٠٠', name_ar: ' النمو بلس ', reason: 'new prices' }
    const r = planChanges(growth(), f)
    expect(r).toEqual({ ok: true, changed: ['name_ar', 'monthly_price', 'daily_broadcast_limit'], body: { reason: 'new prices', name_ar: 'النمو بلس', monthly_price: 159_950, daily_broadcast_limit: 60_000 } })
  })

  it('says when nothing changed, and which fields need a look', () => {
    expect(planChanges(growth(), { ...planForm(growth()), reason: 'nothing' })).toEqual({ ok: true, changed: [], body: { reason: 'nothing' } })
    const bad = planChanges(growth(), { ...planForm(growth()), seats: '0', annual_discount_percent: '101', monthly_price: '-5', name_en: ' ', reason: 'x' })
    expect(bad).toEqual({ ok: false, fields: ['name_en', 'monthly_price', 'seats', 'annual_discount_percent', 'reason'] })
  })

  it('lists before and after for the confirm step', () => {
    const r = planChanges(growth(), { ...planForm(growth()), active: false, seats: '10', reason: 'retire' })
    if (!r.ok) throw new Error('expected ok')
    expect(planDiff(growth(), r.body, r.changed)).toEqual([{ field: 'seats', before: 5, after: 10 }, { field: 'active', before: true, after: false }])
  })

  it('shows values with Western digits in both languages', () => {
    expect(plain(planFieldText('monthly_price', 149_900, 'en', 'On', 'Off'))).toBe('EGP 1,499')
    expect(hasEasternDigits(planFieldText('daily_broadcast_limit', 250_000, 'ar', 'نعم', 'لا'))).toBe(false)
    expect(planFieldText('annual_discount_percent', 15, 'en', 'On', 'Off')).toBe('15%')
    expect(planFieldText('active', false, 'en', 'On sale', 'Hidden')).toBe('Hidden')
  })

  it('computes the yearly price like the API (rounded down to the piastre)', () => {
    expect(annualPrice(149_900, 15)).toBe(Math.floor(149_900 * 12 * 85 / 100))
    expect(annualPrice(49_999, 15)).toBe(509_989)
  })
})

describe('plans: text', () => {
  it('has every field label, error and message in both languages', () => {
    const keys = [...PLAN_FIELDS.map((f) => `plans.fields.${f}`), ...PLAN_FIELDS.filter((f) => f !== 'active').map((f) => `plans.invalid.${f}`), 'plans.invalid.reason',
      'plans.rule', 'plans.confirmHint', 'nav.plans', 'plans.errors.stepUp', 'plans.errors.trialHidden', 'plans.errors.forbidden', 'plans.errors.notFound',
      'limits.source.plan', 'limits.source.planLine', 'shell.permissions.plans.manage']
    for (const k of keys) {
      for (const [name, tree] of [['ar', ar], ['en', en]] as const) expect(at(tree as Tree, k), `${name}: ${k}`).toBeTypeOf('string')
    }
    // Arabic copy writes WhatsApp in Latin letters
    expect(JSON.stringify((ar as Tree).plans)).not.toContain('واتساب')
  })

  it('explains the problems the page can meet', () => {
    expect(planErrorKey(toProblem(401, { code: 'step-up-required' }))).toBe('plans.errors.stepUp')
    expect(planErrorKey(toProblem(409, { code: 'plan-trial-hidden' }))).toBe('plans.errors.trialHidden')
    expect(planErrorKey(toProblem(403, {}))).toBe('plans.errors.forbidden')
    expect(planErrorKey(toProblem(422, { code: 'validation-failed' }))).toBeNull()
  })
})
