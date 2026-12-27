import { describe, expect, it } from 'vitest'
import { HELP_TOPICS } from '../../../web/app/utils/help'
import { checklistProgress } from '../../../web/layers/ui/utils/kit'
import { notYet, shownSteps, startGroups, startSet, startStanding, stepGuide, stepLook, stepsReady, START_STORES, type StartFeature, type StartStep } from '../../app/utils/start'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const f = (feature: string, group: StartFeature['group'], over: Partial<StartFeature> = {}): StartFeature => ({ feature, group, stores: [...START_STORES], on: false, why: null, detail: null, reason: null, ends_at: null, paused: false, can_turn_on: true, ...over })
const FEATURES = [f('commerce', 'connect', { stores: ['easyorders', 'woocommerce', 'custom'] }), f('commerce_woocommerce', 'connect', { stores: ['woocommerce'] }), f('own_meta_app', 'connect'), f('risk', 'confirm'), f('campaigns', 'grow')]
const s = (id: StartStep['id'], over: Partial<StartStep> = {}): StartStep => ({ id, optional: id === 'team' || id === 'two_factor', state: 'todo', waits_for: null, at: null, phone: null, platforms: [], count: null, more: false, last_at: null, note: null, ...over })

describe('the starting set', () => {
  it('is what the API says for each kind of shop, by group', () => {
    expect(startSet(FEATURES, 'easyorders').map((x) => x.feature)).toEqual(['commerce', 'own_meta_app', 'risk', 'campaigns'])
    expect(startSet(FEATURES, 'none').map((x) => x.feature)).toEqual(['own_meta_app', 'risk', 'campaigns'])
    expect(startGroups(startSet(FEATURES, 'woocommerce')).map((g) => [g.id, g.items.length])).toEqual([['connect', 3], ['confirm', 1], ['grow', 1]])
  })

  it('counts what is on, and what the button would still turn on', () => {
    expect(startStanding(startSet(FEATURES, 'none'))).toMatchObject({ on: 0, off: 3, total: 3, started: false, ready: false })
    const some = [f('risk', 'confirm', { on: true, can_turn_on: false }), f('campaigns', 'grow', { why: 'emergency', can_turn_on: false }), f('reports', 'grow', { why: 'not_saved' })]
    expect(startStanding(some)).toMatchObject({ on: 1, off: 2, started: true, ready: false })
    expect(startStanding(some).left.map((x) => x.feature)).toEqual(['reports'])
    expect(startStanding(some.slice(0, 1)).ready).toBe(true)
    expect(startStanding([]).ready).toBe(false)
  })
})

describe('the shop\'s steps', () => {
  it('leaves out what the home page leaves out, except the store a shop is about to get', () => {
    const steps = [s('email', { state: 'done' }), s('store', { state: 'off', waits_for: 'features' }), s('confirmation', { state: 'off', waits_for: 'features' })]
    expect(shownSteps(steps, startSet(FEATURES, 'easyorders')).map((x) => x.id)).toEqual(['email', 'store'])
    expect(shownSteps(steps, startSet(FEATURES, 'none')).map((x) => x.id)).toEqual(['email'])
  })

  it('is ready without the optional steps', () => {
    expect(stepsReady([s('email', { state: 'done' }), s('store', { state: 'off' }), s('team')])).toBe(true)
    expect(stepsReady([s('email', { state: 'done' }), s('template', { state: 'unknown' })])).toBe(false)
  })

  it('has nothing to do before the features are on, nor before the step that comes first', () => {
    expect(stepLook(s('team'), false)).toBe('blocked')
    expect(stepLook(s('team'), true)).toBe('todo')
    expect(stepLook(s('confirmation', { waits_for: 'template' }), true)).toBe('blocked')
    expect(stepLook(s('store', { state: 'off' }), true)).toBe('blocked')
    expect(stepLook(s('template', { state: 'unknown' }), true)).toBe('pending')
    // the fresh shop of the drawing: the number is the one lit up, though nobody can connect it yet
    const fresh = [s('email', { state: 'done' }), s('whatsapp', { waits_for: 'features' }), s('team')].map((x) => ({ id: x.id, state: stepLook(x, false) }))
    expect(checklistProgress(fresh).nextId).toBe('whatsapp')
  })

  it('sends the guide of the way the shop connects today', () => {
    expect(stepGuide('whatsapp', 'easyorders', false)).toBe('own-meta-app')
    expect(stepGuide('whatsapp', 'easyorders', true)).toBe('connect-whatsapp')
    expect(stepGuide('store', 'woocommerce', false)).toBe('connect-woocommerce')
    expect(stepGuide('first_order', 'easyorders', false)).toBeNull()
    for (const store of START_STORES) for (const id of ['whatsapp', 'template', 'store', 'confirmation', 'team', 'two_factor'] as const) expect(HELP_TOPICS).toHaveProperty([stepGuide(id, store, false)!])
  })
})

it('says what is not possible from what the server says it has', () => {
  expect(notYet([{ id: 'shopify', ready: false }, { id: 'ai', ready: true }, { id: 'payments', ready: false }])).toEqual(['shopify', 'payments'])
})

it('has the words of everything the API can answer, in both languages', () => {
  for (const words of [en.start, ar.start]) {
    expect(Object.keys(words.why).sort()).toEqual(['emergency', 'needs', 'not_in_plan', 'not_saved', 'turned_off'])
    expect(Object.keys(words.notYet).sort()).toEqual(['ai', 'couriers', 'google_sheets', 'media_scanner', 'payments', 'shopify', 'social', 'whatsapp_onboarding'])
    expect(Object.keys(words.steps)).toEqual(['email', 'whatsapp', 'template', 'store', 'confirmation', 'first_order', 'team', 'two_factor'])
    expect(Object.keys(words.platforms).sort()).toEqual(['custom', 'easyorders', 'sheets', 'shopify', 'woocommerce'])
    expect(Object.keys(words.stores).sort()).toEqual([...START_STORES].sort())
  }
})
