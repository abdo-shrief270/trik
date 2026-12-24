import { describe, expect, it } from 'vitest'
import { missingStep, STEP_ORDER, nextStep, setupComplete, setupSteps, stepState, storeState, templateState } from '../../app/utils/setup'
import { setupFlow } from '../../layers/onboarding/utils/setupFlow'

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

  it('counts the store step as done for a shop that has no store', () => {
    expect(storeState('todo', true)).toBe('done')
    expect(storeState('todo', false)).toBe('todo')
    expect(storeState('done', false)).toBe('done')
    expect(storeState('noAccess', true)).toBe('noAccess')
    expect(storeState(undefined, true)).toBe('unknown')
    const others = { email: 'done', whatsapp: 'done', template: 'done', confirmation: 'done', firstOrder: 'done' } as const
    expect(setupComplete(setupSteps({ ...others, store: storeState('todo', true) }))).toBe(true)
  })

  it('leaves out a step whose feature is off here, so the checklist can be finished', () => {
    const others = { email: 'done', whatsapp: 'done', template: 'done', confirmation: 'done' } as const
    for (const none of [true, false]) {
      const steps = setupSteps({ ...others, firstOrder: 'todo', store: storeState('soon', none) })
      expect(steps.map((s) => s.id)).not.toContain('store')
      expect(nextStep(steps)?.id).toBe('firstOrder')
      // and the guided setup, which reads this list, leaves it out too
      expect(setupFlow({ whatsapp: stepState(steps, 'whatsapp'), store: stepState(steps, 'store'), rules: stepState(steps, 'confirmation') }).map((s) => s.id)).not.toContain('store')
      expect(setupComplete(setupSteps({ ...others, firstOrder: 'done', store: storeState('soon', none) }))).toBe(true)
    }
  })

  it('reads the template step from the templates\' statuses', () => {
    expect(templateState([])).toBe('todo')
    expect(templateState(['REJECTED'])).toBe('todo')
    expect(templateState(['PENDING', 'REJECTED'])).toBe('pending')
    expect(templateState(['pending', 'APPROVED'])).toBe('done')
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
