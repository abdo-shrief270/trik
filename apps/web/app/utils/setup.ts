/**
 * The home page's setup checklist (what a new workspace needs before confirming orders), kept out of the page so it
 * can be tested. Each step's state comes from an API read; the page links each step to where it's done.
 */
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

/** In the order a new seller does them: each needs the one before (the template needs a number…). */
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

/**
 * This shop's steps. One whose feature is off here (`soon`: its API answers 404, as the stores do where they are not
 * rolled out) is left out, as in the guided setup: nobody can finish it, and the checklist would never go away.
 */
export function setupSteps(states: Partial<Record<StepId, StepState>>): SetupStep[] {
  return STEP_ORDER.map((s) => ({ ...s, state: states[s.id] ?? 'unknown' })).filter((s) => s.state !== 'soon')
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
 * The template step from the templates of the connected numbers: done when one is approved, pending while Meta
 * reviews, todo when there's none (or only rejected ones).
 */
export function templateState(statuses: string[]): StepState {
  const s = statuses.map((x) => x.toLowerCase())
  if (s.includes('approved')) return 'done'
  if (s.some((x) => x === 'pending' || x === 'in_appeal' || x === 'submitted')) return 'pending'
  return 'todo'
}

/** The store step: a shop that said it has no store has nothing left to do here. */
export const storeState = (state: StepState | undefined, withoutStore: boolean | undefined): StepState => (withoutStore && state === 'todo' ? 'done' : state ?? 'unknown')

/**
 * The setup step an empty screen should point at: the first of `needs` (in setup order) that is still to do, or
 * waiting on Meta. Null when they are all done, or their state is unknown (still loading, no access): the screen
 * then keeps its usual empty state.
 */
export function missingStep(steps: SetupStep[], needs: readonly StepId[]): SetupStep | null {
  return steps.find((s) => needs.includes(s.id) && (s.state === 'todo' || s.state === 'pending')) ?? null
}
