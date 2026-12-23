import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { afterStep, doneSteps, openStep, orderMoments, PROBLEM_GROUPS, problemAction, problemRow, SETUP_STEPS, setupFlow } from '../../layers/onboarding/utils/setupFlow'
import { ONBOARDING_FAILURES } from '../../layers/settings/utils/whatsappSetup'

const get = (o: unknown, path: string): unknown => path.split('.').reduce<unknown>((n, k) => (n && typeof n === 'object' ? (n as Record<string, unknown>)[k] : undefined), o)
const both = (key: string) => {
  for (const [lang, l] of [['ar', ar], ['en', en]] as const) expect(get(l, key), `${lang}: ${key}`).toBeTypeOf('string')
}

describe('the guided setup (W50)', () => {
  it('counts only what this shop can do: a feature that is off or a page that is not there is left out', () => {
    const steps = setupFlow({ whatsapp: 'done', store: 'todo', payments: 'soon', couriers: 'todo', rules: 'todo', team: 'todo' }, (id) => id !== 'couriers')
    expect(steps.map((s) => [s.n, s.id])).toEqual([[1, 'whatsapp'], [2, 'store'], [3, 'rules'], [4, 'team']])
    expect(doneSteps(steps)).toBe(1)
    expect(setupFlow({ whatsapp: 'soon' }).map((s) => s.id)).toContain('whatsapp')
  })

  it('opens the step in the address, else the first one still to do', () => {
    const steps = setupFlow({ whatsapp: 'done', store: 'todo', payments: 'soon', couriers: 'soon', rules: 'todo', team: 'done' })
    expect(openStep(steps, 'team')).toBe('team')
    expect(openStep(steps, 'payments')).toBe('store') // not a step here
    expect(openStep(steps, undefined)).toBe('store')
    expect(openStep(setupFlow(Object.fromEntries(SETUP_STEPS.map((s) => [s, 'done']))), null)).toBe('team')
    expect(afterStep(steps, 'store')?.id).toBe('rules')
    expect(afterStep(steps, 'team')).toBeNull()
  })

  it('tells the first order in three moments, and never an event it has no words for', () => {
    const e = (type: string, at: string, data: object = {}, actor_id: string | null = null) => ({ type, at, actor_id, data: data as Record<string, unknown> })
    const story = orderMoments([
      e('status_changed', '2026-12-23T10:03:00Z', { from: 'confirming', to: 'confirmed' }), e('created', '2026-12-23T10:00:00Z'), e('risk_flagged', '2026-12-23T10:00:01Z'), e('updated', '2026-12-23T10:00:02Z'),
      e('confirmation_sent', '2026-12-23T10:01:00Z'), e('status_changed', '2026-12-23T10:01:00Z', { from: 'new', to: 'confirming' }), e('something_new', '2026-12-23T10:02:00Z'),
    ])
    expect(story.map((m) => [m.id, m.byTeam])).toEqual([['arrived', false], ['asked', false], ['confirmed', false]])
    expect(orderMoments([e('status_changed', '2026-12-23T10:03:00Z', { to: 'confirmed' }, 'u1')])[0]).toMatchObject({ id: 'confirmed', byTeam: true })
    expect(orderMoments([e('updated', '2026-12-23T10:00:00Z'), e('updated', '2026-12-23T11:00:00Z')])).toEqual([])
    for (const k of ['label', 'arrived', 'arrivedFrom', 'asked', 'confirmed', 'confirmedTeam']) both(`setup.first.story.${k}`)
  })

  it('has its words', () => {
    for (const s of SETUP_STEPS) for (const k of ['title', 'sub', 'body']) both(`setup.steps.${s}.${k}`)
    for (const s of ['payments', 'couriers', 'rules', 'team']) for (const k of ['action', 'done']) both(`setup.steps.${s}.${k}`)
  })
})

describe('connection problems (W53)', () => {
  it('explains every way a connection can stop, once', () => {
    const rows = PROBLEM_GROUPS.flatMap((g) => g.codes)
    expect(new Set(rows).size).toBe(rows.length)
    for (const code of Object.keys(ONBOARDING_FAILURES)) expect(problemRow(code), code).not.toBeNull()
    for (const g of PROBLEM_GROUPS) both(`setup.problems.groups.${g.id}`)
    for (const c of rows) for (const k of ['title', 'body', 'next']) both(`whatsapp.onboard.failures.${c}.${k}`)
    for (const c of ['plan-number-limit', 'number-limit']) for (const k of ['title', 'body']) both(`setup.problems.general.${c}.${k}`)
  })

  it('reads a code from the address safely, and knows its next step', () => {
    expect(problemRow('onboarding-state-invalid')).toBe('state-forged')
    expect(problemRow('<script>')).toBeNull()
    expect(problemRow(['network'])).toBeNull()
    expect(problemAction('email-not-verified')).toBe('account')
    expect(problemAction('plan-number-limit')).toBe('billing')
    expect(problemAction('network')).toBe('retry')
  })
})
