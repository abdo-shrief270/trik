/**
 * Pure logic of "Start a shop" (a workspace › Start), tested in tests/unit/start.spec.ts. The API says which features a kind
 * of shop starts with, what is on and why not, where each of the shop's steps stands and what the server can't do yet;
 * nothing here decides any of it.
 */
import type { components } from '../types/api'
import type { ChecklistItem } from '../../../web/layers/ui/components/UiChecklist.vue'
import type { HelpTopic } from '../../../web/app/utils/help'

export type StartShop = components['schemas']['AdminStartShop']
export type StartFeature = components['schemas']['AdminStartFeature']
export type StartStep = components['schemas']['AdminSetupStep']
export type StartStore = StartShop['store']

export const START_STORES = ['easyorders', 'woocommerce', 'custom', 'none'] as const satisfies readonly StartStore[]

/** What a shop that sells there starts with. */
export const startSet = (features: readonly StartFeature[], store: StartStore) => features.filter((f) => f.stores.includes(store))

/** The set by group, in the API's order. */
export function startGroups(set: readonly StartFeature[]): { id: StartFeature['group']; items: StartFeature[] }[] {
  const groups: { id: StartFeature['group']; items: StartFeature[] }[] = []
  for (const f of set) {
    const group = groups.find((g) => g.id === f.group)
    if (group) group.items.push(f)
    else groups.push({ id: f.group, items: [f] })
  }
  return groups
}

/**
 * Where the set stands. `left`: what the button would turn on. `started`: at least one is on, so the shop has something to do.
 * `ready`: all of them are on.
 */
export function startStanding(set: readonly StartFeature[]) {
  const on = set.filter((f) => f.on).length
  return { on, off: set.length - on, total: set.length, left: set.filter((f) => f.can_turn_on), started: on > 0, ready: set.length > 0 && on === set.length }
}

/**
 * The shop's steps to show: the seller's home page leaves out a step whose feature is off, and here it stays while turning the
 * set on would bring it (the store, for a shop that has one).
 */
export const shownSteps = (steps: readonly StartStep[], set: readonly StartFeature[]) => steps.filter((s) => s.state !== 'off' || (s.id === 'store' && set.some((f) => f.feature === 'commerce')))

/** Every step the shop needs is done; the optional ones may be open, as on its home page. */
export const stepsReady = (steps: readonly StartStep[]) => steps.filter((s) => !s.optional && s.state !== 'off').every((s) => s.state === 'done')

/** How the checklist draws a step: nobody can do one that waits for another, nor anything before the features are on. */
export function stepLook(step: StartStep, started: boolean): ChecklistItem['state'] {
  if (step.state === 'done') return 'done'
  if (step.state === 'pending' || step.state === 'unknown') return 'pending'
  return step.state === 'todo' && !step.waits_for && started ? 'todo' : 'blocked'
}

/** The seller guide that explains a step, for the link staff send. Null: there is nothing to explain (they are waiting for an order). */
export function stepGuide(id: StartStep['id'], store: StartStore, oneClick: boolean): HelpTopic | null {
  switch (id) {
    case 'whatsapp': return oneClick ? 'connect-whatsapp' : 'own-meta-app'
    case 'template': return 'message-templates'
    case 'store': return store === 'woocommerce' ? 'connect-woocommerce' : store === 'custom' ? 'connect-custom' : 'connect-store'
    case 'confirmation': return 'confirmation-rules'
    case 'team': return 'team-and-roles'
    case 'two_factor': return 'two-step'
    default: return null
  }
}

/** What a new shop must not be promised: what this server is not connected to. */
export const notYet = (connections: StartShop['connections']) => connections.filter((c) => !c.ready).map((c) => c.id)
