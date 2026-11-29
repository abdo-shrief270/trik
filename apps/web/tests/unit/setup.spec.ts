import { describe, expect, it } from 'vitest'
import { STEP_ORDER, nextStep, setupComplete, setupSteps, templateState } from '../../app/utils/setup'

describe('setup checklist', () => {
  it('lists the steps in the order a seller does them, each with where to do it', () => {
    expect(STEP_ORDER.map((s) => s.id)).toEqual(['email', 'whatsapp', 'template', 'store', 'confirmation', 'team'])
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

  it('is complete without the optional team step', () => {
    const all = { email: 'done', whatsapp: 'done', template: 'done', store: 'done', confirmation: 'done' } as const
    expect(setupComplete(setupSteps({ ...all, team: 'todo' }))).toBe(true)
    expect(setupComplete(setupSteps({ ...all, template: 'pending' }))).toBe(false)
  })

  it('reads the template step from the templates\' statuses', () => {
    expect(templateState([])).toBe('todo')
    expect(templateState(['REJECTED'])).toBe('todo')
    expect(templateState(['PENDING', 'REJECTED'])).toBe('pending')
    expect(templateState(['pending', 'APPROVED'])).toBe('done')
  })
})
