/**
 * The home page's setup checklist (what a new workspace needs before confirming orders), kept out of the page so it
 * can be tested. The steps, their order and their states come from the API (`GET /workspace/setup`), the same source as
 * "Start a shop" in Trik HQ; here is only where each one is done and how it looks.
 */
import type { components } from '~/types/api'

type ApiStep = components['schemas']['SetupStep']
export type StepState = 'done' | 'todo' | 'pending' | 'noAccess' | 'needsEmail' | 'unknown' | 'soon'

export type StepId = 'email' | 'whatsapp' | 'template' | 'store' | 'confirmation' | 'firstOrder' | 'team' | 'twoFactor'

export interface SetupStep {
  id: StepId
  icon: 'mail' | 'phone' | 'inbox' | 'store' | 'rules' | 'user' | 'checkCircle' | 'devices'
  state: StepState
  to: string
  /** Optional steps don't hold the workspace back from confirming orders. */
  optional?: boolean
}

/** Where each step is done; the order is the API's, and this one only until it answered. */
export const STEP_ORDER: Omit<SetupStep, 'state'>[] = [
  { id: 'email', icon: 'mail', to: '/settings/profile' },
  { id: 'whatsapp', icon: 'phone', to: '/settings/whatsapp' },
  { id: 'template', icon: 'inbox', to: '/settings/whatsapp' },
  { id: 'store', icon: 'store', to: '/settings/stores' },
  { id: 'confirmation', icon: 'rules', to: '/confirmations/settings' },
  // the outcome of the steps above (#51): the first order a customer confirmed on WhatsApp, or the team by hand
  { id: 'firstOrder', icon: 'checkCircle', to: '/confirmations' },
  { id: 'team', icon: 'user', to: '/settings/team', optional: true },
  { id: 'twoFactor', icon: 'devices', to: '/settings/security', optional: true },
]

const IDS: Record<ApiStep['id'], StepId> = { email: 'email', whatsapp: 'whatsapp', template: 'template', store: 'store', confirmation: 'confirmation', first_order: 'firstOrder', team: 'team', two_factor: 'twoFactor' }
const STATES: Record<ApiStep['state'], StepState> = { done: 'done', todo: 'todo', pending: 'pending', off: 'soon', unknown: 'unknown', no_access: 'noAccess', needs_email: 'needsEmail' }

/**
 * This shop's steps, as the API answered them; null while it hasn't, or couldn't. One whose feature is off here (`off`) is left
 * out, as in the guided setup: nobody can finish it, and the checklist would never go away. A step this build doesn't know (a
 * newer API) is left out too.
 */
export function setupSteps(answer: readonly ApiStep[] | null | undefined): SetupStep[] {
  if (!answer) return STEP_ORDER.map((s) => ({ ...s, state: 'unknown' }))
  return answer.flatMap((a) => {
    const step = STEP_ORDER.find((s) => s.id === IDS[a.id])
    return step && a.state !== 'off' ? [{ ...step, optional: a.optional, state: STATES[a.state] ?? 'unknown' }] : []
  })
}

/** One step's state in that list; `soon` for a step that was left out of it. */
export const stepState = (steps: readonly SetupStep[], id: StepId): StepState => steps.find((s) => s.id === id)?.state ?? 'soon'

/** The first step someone can act on now ('todo'); waiting for Meta or for an admin isn't actionable. */
export function nextStep(steps: SetupStep[]): SetupStep | null {
  return steps.find((s) => s.state === 'todo' && !s.optional) ?? steps.find((s) => s.state === 'todo') ?? null
}

/** Everything that matters is done (optional steps may still be open). */
export function setupComplete(steps: SetupStep[]): boolean {
  return steps.filter((s) => !s.optional).every((s) => s.state === 'done')
}

/**
 * The setup step an empty screen should point at: the first of `needs` (in setup order) that is still to do, or
 * waiting on Meta. Null when they are all done, or their state is unknown (still loading, no access): the screen
 * then keeps its usual empty state.
 */
export function missingStep(steps: SetupStep[], needs: readonly StepId[]): SetupStep | null {
  return steps.find((s) => needs.includes(s.id) && (s.state === 'todo' || s.state === 'pending')) ?? null
}
