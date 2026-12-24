import { describe, expect, it } from 'vitest'
import type { Feature, FeatureChange } from '../../app/utils/features'
import { RULES, byCairoDay, calendarWeeks, effectLines, idleChanges, rebaseForm, ruleMark, sameEffect, featureArea, featureChange, featureErrorKey, featureNow, featureForm, featureWords, filterFeatures, groupByArea, hasPercent, matrixChanges, noFilters, picksIgnored, plansRemoved, rollbackTarget, rolloutSteps, ruleRows, stageTone, whereKey } from '../../app/utils/features'
import { toProblem } from '../../app/utils/admin'
import { fromCairoInput, toCairoInput } from '../../app/utils/time'

const NOW = Date.parse('2026-12-23T10:00:00Z')
const f = (over: Partial<Feature> = {}) => ({ feature: 'campaigns', state: 'plans', plans: ['growth'], percent: 100, stage: 'beta', seller_view: 'locked', expected_at: null, emergency_at: null, config: 'none', next_change: null, ...over }) as unknown as Feature
const c = (over: Partial<FeatureChange>) => ({ id: 'x', status: 'done', state: null, plans: null, percent: null, at: '2026-12-01T08:00:00Z', reason: 'r', created_by: null, ...over }) as unknown as FeatureChange
const change = (feature: Feature, patch: Partial<ReturnType<typeof featureForm>>) => featureChange(feature, { ...featureForm(feature, toCairoInput), ...patch }, fromCairoInput, NOW)

describe('where a feature stands', () => {
  it('says stopped before anything else, and what the server setting does when nothing is decided here', () => {
    expect(whereKey(f({ emergency_at: '2026-12-01T00:00:00Z' }))).toBe('stopped')
    expect(whereKey(f({ state: 'default', config: 'all' }))).toBe('default_all')
    expect(whereKey(f({ state: 'default', config: 'list' }))).toBe('default_list')
    expect(whereKey(f({ state: 'picked' }))).toBe('picked')
  })

  it("knows picked customers count for nothing on the server's setting, off, or stopped (the resolver reads them last)", () => {
    expect(picksIgnored(f({ state: 'default' }))).toBe('default')
    expect(picksIgnored(f({ state: 'off' }))).toBe('off')
    expect(picksIgnored(f({ state: 'picked', emergency_at: '2026-12-01T00:00:00Z' }))).toBe('stopped')
    for (const state of ['picked', 'plans', 'everyone'] as const) expect(picksIgnored(f({ state }))).toBeNull()
  })

  it('puts every feature in an area and never drops one it does not know', () => {
    expect(featureArea('commerce_sheets')).toBe('stores')
    expect(featureArea('brand_new')).toBe('other')
    const groups = groupByArea([{ feature: 'brand_new' }, { feature: 'automations' }, { feature: 'campaigns' }])
    expect(groups.map((g) => [g.id, g.rows.map((r) => r.feature)])).toEqual([['growth', ['campaigns', 'automations']], ['other', ['brand_new']]])
    expect(featureWords('brand_new')).toBe('Brand new')
    expect([stageTone('live'), stageTone('pilot'), stageTone(null)]).toEqual(['ok', 'warn', 'mute'])
    expect(hasPercent('picked')).toBe(false)
  })

  it('filters by name, state, area, stage, plan, what sellers see and a scheduled change', () => {
    const rows = [f(), f({ feature: 'risk', state: 'everyone', plans: null, stage: null, seller_view: 'hidden', next_change: { at: 'x' } as never })]
    const keys = (over: object) => filterFeatures(rows, { ...noFilters(), ...over }, (k) => (k === 'risk' ? 'درجة الخطر' : 'Campaigns')).map((r) => r.feature)
    expect(keys({})).toEqual(['campaigns', 'risk'])
    expect(keys({ q: 'خطر' })).toEqual(['risk'])
    expect(keys({ q: 'CAMP' })).toEqual(['campaigns'])
    expect(keys({ plan: 'growth' })).toEqual(['campaigns'])
    expect(keys({ stage: 'none' })).toEqual(['risk'])
    expect(keys({ view: 'locked' })).toEqual(['campaigns'])
    expect(keys({ scheduled: true })).toEqual(['risk'])
    expect(keys({ area: 'growth', state: 'everyone' })).toEqual([])
  })
})

describe('the rollout', () => {
  const steps = rolloutSteps([
    c({ id: 'old', percent: 50, at: '2026-10-01T08:00:00Z' }),
    c({ id: 'a', state: 'everyone', percent: 5, at: '2026-12-01T08:00:00Z' }),
    c({ id: 'gone', percent: 10, status: 'cancelled', at: '2026-12-05T08:00:00Z' }),
    c({ id: 'd', percent: 100, status: 'scheduled', at: '2026-12-29T08:00:00Z' }),
    c({ id: 'b', percent: 25, at: '2026-12-15T08:00:00Z' }),
  ])

  it('shows only the rollout running now, oldest first, and which step it is in', () => {
    expect(steps.map((s) => [s.id, s.status])).toEqual([['a', 'done'], ['b', 'running'], ['d', 'scheduled']])
    expect(rolloutSteps([c({ state: 'everyone', percent: 100 })]).map((s) => s.status)).toEqual(['done'])
    expect(rolloutSteps([c({ percent: 5 }), c({ state: 'off', at: '2026-12-02T08:00:00Z' })])).toEqual([])
    expect(rolloutSteps(null)).toEqual([])
  })

  it('knows a step planned ahead never takes the percent down, as the API folds it', () => {
    const now = [
      c({ id: 'a', state: 'everyone', percent: 5, at: '2026-12-01T08:00:00Z' }), c({ id: 'full', percent: 100, at: '2026-12-10T08:00:00Z' }),
      c({ id: 'late', percent: 25, scheduled: true, at: '2026-12-15T08:00:00Z' }), c({ id: 'next', percent: 50, scheduled: true, status: 'scheduled', at: '2026-12-29T08:00:00Z' }),
    ]
    expect([...idleChanges(now)]).toEqual(['late', 'next'])
    // it happened and changed nothing: 100 % is what runs, not 25 %. One still to come stays on screen, marked
    expect(rolloutSteps(now).map((s) => [s.id, s.status, s.idle])).toEqual([['a', 'done', false], ['full', 'done', false], ['next', 'scheduled', true]])
    // a roll back made now does lower it, and another state or other plans start again
    expect(idleChanges([now[0]!, c({ id: 'back', percent: 1, at: '2026-12-02T08:00:00Z' })]).size).toBe(0)
    expect(idleChanges([now[1]!, now[0]!, c({ id: 'p', state: 'plans', plans: ['growth'], percent: 10, scheduled: true, at: '2026-12-29T08:00:00Z' })]).size).toBe(0)
  })

  it('says who a step is for when it changes that too', () => {
    expect(rolloutSteps([c({ id: 'p', state: 'plans', plans: ['growth'], percent: 100, scheduled: true, status: 'scheduled', at: '2026-12-29T08:00:00Z' })])[0]).toMatchObject({ state: 'plans', plans: ['growth'], percent: 100 })
  })

  it('rolls back to the last lower step that happened', () => {
    expect(rollbackTarget(steps, 25)).toBe(5)
    expect(rollbackTarget(steps, 5)).toBeNull()
  })
})

describe('the change a form asks for', () => {
  it('is empty until something differs', () => {
    expect(change(f(), {})).toEqual({ changes: [], body: {}, problems: [] })
    expect(change(f({ expected_at: '2027-01-10T08:00:30Z' }), {}).changes).toEqual([])
  })

  it('sends only what differs, with its timing', () => {
    expect(change(f(), { state: 'everyone' })).toEqual({ changes: ['state'], body: { state: 'everyone', percent: 100 }, problems: [] })
    expect(change(f(), { plans: ['growth', 'scale'], timing: 'date', at: '2026-12-29T10:00' }).body).toEqual({ plans: ['growth', 'scale'], at: '2026-12-29T08:00:00.000Z' })
    expect(change(f(), { stage: '', seller_view: 'hidden' }).body).toEqual({ stage: null, seller_view: 'hidden' })
  })

  it('names what is missing or wrong instead of sending it', () => {
    expect(change(f(), { plans: [] }).problems).toEqual(['plans'])
    expect(change(f(), { state: 'everyone', timing: 'date', at: '' }).problems).toEqual(['at'])
    expect(change(f(), { state: 'everyone', timing: 'date', at: '2026-12-01T10:00' }).problems).toEqual(['atPast'])
    const steps = (rows: { percent: string; at: string }[]) => change(f(), { timing: 'steps', steps: rows }).problems
    expect(steps([{ percent: '5', at: '' }, { percent: '100', at: '2026-12-29T10:00' }])).toEqual([])
    expect(steps([{ percent: '5', at: '' }, { percent: '100', at: '' }])).toEqual(['steps'])
    expect(steps([{ percent: '0', at: '' }])).toEqual(['steps'])
    expect(steps([{ percent: '2.5', at: '' }])).toEqual(['steps'])
    expect(steps([{ percent: '50', at: '' }, { percent: '25', at: '2026-12-29T10:00' }])).toEqual(['stepsOrder'])
    expect(steps([{ percent: '5', at: '2026-12-29T10:00' }, { percent: '25', at: '2026-12-28T10:00' }])).toEqual(['stepsOrder'])
  })

  it('reads the digits of an Arabic keyboard', () => {
    expect(change(f(), { timing: 'steps', steps: [{ percent: '٢٥', at: '' }] })).toMatchObject({ problems: [], body: { steps: [{ percent: 25, at: null }] } })
    expect(change(f(), { timing: 'steps', steps: [{ percent: '', at: '' }] }).problems).toEqual(['steps'])
  })

  it("keeps what was typed over someone else's change, and never puts theirs back", () => {
    const before = f({ stage: 'beta', plans: ['growth'] })
    const typed = { ...featureForm(before, toCairoInput), seller_view: 'hidden' as const }
    const theirs = f({ stage: 'live', plans: ['growth', 'scale'] })
    const form = rebaseForm(featureForm(before, toCairoInput), featureForm(theirs, toCairoInput), typed)
    expect(featureChange(theirs, form, fromCairoInput, NOW)).toEqual({ changes: ['seller_view'], body: { seller_view: 'hidden' }, problems: [] })
    // and the save knows the feature is another one
    expect(ruleMark(theirs)).not.toBe(ruleMark(before))
    expect(ruleMark(f({ plans: ['a', 'b'] }))).toBe(ruleMark(f({ plans: ['b', 'a'] })))
    expect(ruleMark(f({ on: 3 }))).toBe(ruleMark(f({ on: 4 })))
  })

  it('spots a plan taken out: that belongs to the plan matrix, which asks what customers keep', () => {
    const form = featureForm(f({ plans: ['growth', 'scale'] }), toCairoInput)
    expect(plansRemoved(f({ plans: ['growth', 'scale'] }), { ...form, plans: ['scale'] })).toEqual(['growth'])
    expect(plansRemoved(f(), { ...form, state: 'off' })).toEqual([])
  })
})

describe('what a change touches', () => {
  it('lists each feature that turns on or off, and none that does not', () => {
    expect(effectLines({ changes: { campaigns: { turns_on: 12, turns_off: 0 }, risk: { turns_on: 0, turns_off: 0 }, crm: { turns_off: 3 } } } as never)).toEqual([{ feature: 'campaigns', on: 12, off: 0 }, { feature: 'crm', on: 0, off: 3 }])
    expect(effectLines(null)).toEqual([])
  })

  it('knows when a second look says something else than the first', () => {
    const e = (over: object) => ({ at: 'x', changes: { campaigns: { turns_on: 12, turns_off: 0 } }, needs: [], ...over }) as never
    expect(sameEffect(e({}), e({ at: 'later' }))).toBe(true)
    expect(sameEffect(e({}), e({ changes: { campaigns: { turns_on: 13, turns_off: 0 } } }))).toBe(false)
    expect(sameEffect(e({}), e({ needs: [{ feature: 'risk', workspaces: 2 }] }))).toBe(false)
  })

  it('orders the counts by the rule that wins', () => {
    expect(ruleRows({ off: 2, plan: 5, emergency: 0, override: 1, later_rule: 4 })).toEqual([{ rule: 'override', n: 1 }, { rule: 'plan', n: 5 }, { rule: 'off', n: 2 }, { rule: 'later_rule', n: 4 }])
    expect(new Set(RULES).size).toBe(RULES.length)
  })

  it('has its own words for the refusals it knows only', () => {
    expect(featureErrorKey({ code: 'feature-needs' })).toBe('ff.errors.feature-needs')
    expect(featureErrorKey({ code: 'surprise' })).toBeNull()
  })

  it('finds the ticks that differ in the plan matrix', () => {
    const saved = [{ feature: 'campaigns', plans: ['growth', 'scale'] }, { feature: 'crm', plans: [] }]
    expect(matrixChanges(saved, { campaigns: ['scale'], crm: ['scale'] })).toEqual([{ feature: 'campaigns', plan: 'growth', included: false }, { feature: 'crm', plan: 'scale', included: true }])
    expect(matrixChanges(saved, {})).toEqual([])
  })
})

describe('the release calendar', () => {
  it('starts on a Saturday, the first day of the Egyptian week', () => {
    const weeks = calendarWeeks('2026-12-23', 6)
    expect(weeks).toHaveLength(6)
    expect(weeks[0]).toEqual(['2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'])
    expect(calendarWeeks('2026-12-19', 1)[0]![0]).toBe('2026-12-19')
    expect(calendarWeeks('2026-12-18', 1)[0]![0]).toBe('2026-12-12')
  })

  it('puts a release on its Cairo day', () => {
    const map = byCairoDay([{ at: '2026-12-28T22:30:00Z' }, { at: null }, { at: '2026-12-29T08:00:00Z' }])
    expect([...map.entries()].map(([d, r]) => [d, r.length])).toEqual([['2026-12-29', 2]])
  })
})

describe('a feature someone else changed (409 feature-changed)', () => {
  it('is read from the answer, and only from that answer', () => {
    const current = { feature: 'campaigns', state: 'off', version: 'v2' }
    const p = toProblem(409, { code: 'feature-changed', feature: 'campaigns', current })
    expect(featureNow(p)).toEqual(current)
    expect(p.feature).toBe('campaigns')
    expect(featureNow(toProblem(409, { code: 'feature-paused', current }))).toBeNull()
    expect(featureNow(toProblem(409, { code: 'feature-changed', current: 'x' }))).toBeNull()
  })
})
