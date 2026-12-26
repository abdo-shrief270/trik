import { describe, expect, it } from 'vitest'
import { missingStep, STEP_ORDER, nextStep, setupComplete, setupSteps as fromApi, stepState, type StepId, type StepState } from '../../app/utils/setup'
import { setupFlow } from '../../layers/onboarding/utils/setupFlow'

type Answer = NonNullable<Parameters<typeof fromApi>[0]>[number]
const API_STATES: Record<StepState, Answer['state']> = { done: 'done', todo: 'todo', pending: 'pending', soon: 'off', unknown: 'unknown', noAccess: 'no_access', needsEmail: 'needs_email' }
/** The API's answer with these states, in its order; what a test doesn't name is `unknown`. */
const setupSteps = (states: Partial<Record<StepId, StepState>>) => fromApi(STEP_ORDER.map((s): Answer => ({ id: ({ firstOrder: 'first_order', twoFactor: 'two_factor' } as Record<string, Answer['id']>)[s.id] ?? s.id as Answer['id'], optional: !!s.optional, state: API_STATES[states[s.id] ?? 'unknown'] })))

describe('setup checklist', () => {
  it('lists the steps in the order a seller does them, each with where to do it', () => {
    expect(STEP_ORDER.map((s) => s.id)).toEqual(['email', 'whatsapp', 'template', 'store', 'confirmation', 'firstOrder', 'team', 'twoFactor'])
    expect(STEP_ORDER.find((s) => s.id === 'firstOrder')?.to).toBe('/confirmations')
    expect(STEP_ORDER.filter((s) => s.optional).map((s) => s.id)).toEqual(['team', 'twoFactor'])
    expect(STEP_ORDER.find((s) => s.id === 'whatsapp')?.to).toBe('/settings/whatsapp')
    expect(STEP_ORDER.find((s) => s.id === 'confirmation')?.to).toBe('/confirmations/settings')
    expect(setupSteps({}).every((s) => s.state === 'unknown')).toBe(true)
  })

  it('points to the first thing to do now, skipping what waits on Meta or an admin', () => {
    const steps = setupSteps({ email: 'done', whatsapp: 'done', template: 'pending', store: 'noAccess', confirmation: 'todo', team: 'todo' })
    expect(nextStep(steps)?.id).toBe('confirmation')
    expect(nextStep(setupSteps({ email: 'done', whatsapp: 'done', template: 'done', store: 'done', confirmation: 'done', team: 'todo' }))?.id).toBe('team')
    expect(nextStep(setupSteps({ email: 'todo', whatsapp: 'todo' }))?.id).toBe('email')
  })

  it('is complete with the first confirmed order, without the optional steps (team, two-step sign-in)', () => {
    const all = { email: 'done', whatsapp: 'done', template: 'done', store: 'done', confirmation: 'done', firstOrder: 'done' } as const
    expect(setupComplete(setupSteps({ ...all, team: 'todo', twoFactor: 'todo' }))).toBe(true)
    expect(setupComplete(setupSteps({ ...all, firstOrder: 'todo' }))).toBe(false)
    expect(nextStep(setupSteps({ ...all, firstOrder: 'todo', team: 'todo' }))?.id).toBe('firstOrder')
    expect(nextStep(setupSteps({ ...all, team: 'done', twoFactor: 'todo' }))?.id).toBe('twoFactor')
    expect(setupComplete(setupSteps({ ...all, template: 'pending' }))).toBe(false)
  })

  it('takes the steps, their order and what is optional from the API', () => {
    const steps = fromApi([{ id: 'whatsapp', optional: false, state: 'done' }, { id: 'email', optional: true, state: 'todo' }, { id: 'a_newer_step' as Answer['id'], optional: false, state: 'todo' }])
    expect(steps.map((s) => [s.id, s.optional, s.state])).toEqual([['whatsapp', false, 'done'], ['email', true, 'todo']])
    // no answer (yet): every step is there, and nothing is said about it
    expect(fromApi(null).map((s) => s.state)).toEqual(STEP_ORDER.map(() => 'unknown'))
  })

  it('leaves out a step whose feature is off here, so the checklist can be finished', () => {
    const others = { email: 'done', whatsapp: 'done', template: 'done', confirmation: 'done' } as const
    const steps = setupSteps({ ...others, firstOrder: 'todo', store: 'soon' })
    expect(steps.map((s) => s.id)).not.toContain('store')
    expect(nextStep(steps)?.id).toBe('firstOrder')
    // and the guided setup, which reads this list, leaves it out too
    expect(setupFlow({ whatsapp: stepState(steps, 'whatsapp'), store: stepState(steps, 'store'), rules: stepState(steps, 'confirmation') }).map((s) => s.id)).not.toContain('store')
    expect(setupComplete(setupSteps({ ...others, firstOrder: 'done', store: 'soon' }))).toBe(true)
  })
})

describe('the setup step an empty screen points at', () => {
  it('is the first needed step still to do, in setup order', () => {
    const steps = setupSteps({ email: 'done', whatsapp: 'done', template: 'todo', store: 'todo', confirmation: 'todo' })
    expect(missingStep(steps, ['whatsapp', 'template', 'store', 'confirmation'])?.id).toBe('template')
    expect(missingStep(steps, ['store'])?.id).toBe('store')
    expect(missingStep(steps, ['whatsapp'])).toBeNull()
  })

  it('names a step waiting on Meta, and stays quiet when the state is unknown or out of reach', () => {
    expect(missingStep(setupSteps({ whatsapp: 'done', template: 'pending' }), ['whatsapp', 'template'])?.state).toBe('pending')
    expect(missingStep(setupSteps({}), ['whatsapp', 'store'])).toBeNull()
    expect(missingStep(setupSteps({ whatsapp: 'noAccess', store: 'soon' }), ['whatsapp', 'store'])).toBeNull()
  })
})
