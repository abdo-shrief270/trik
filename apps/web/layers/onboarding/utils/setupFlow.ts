/**
 * The guided setup (W50): its steps in order, which of them this shop has, and which one to open. Pure, tested in
 * tests/unit/setupFlow.spec.ts. What is done comes from useSetup() and the API; nothing is remembered here.
 */
import type { StepState } from '../../../app/utils/setup'
import { ONBOARDING_FAILURES, type FailureAction } from '../../settings/utils/whatsappSetup'

export const SETUP_STEPS = ['whatsapp', 'store', 'payments', 'couriers', 'rules', 'team'] as const
export type SetupStepId = (typeof SETUP_STEPS)[number]
export interface FlowStep { id: SetupStepId; n: number; state: StepState }

/**
 * The steps of this shop, numbered. One whose feature is off here (`soon`: its API answers 404), or that has no page to
 * do it on, is left out, so the count is always of things the person can finish. WhatsApp and the rules are always there.
 */
export function setupFlow(states: Partial<Record<SetupStepId, StepState>>, hasPage: (id: SetupStepId) => boolean = () => true): FlowStep[] {
  return SETUP_STEPS.filter((id) => id === 'whatsapp' || id === 'rules' || (states[id] !== 'soon' && hasPage(id))).map((id, i) => ({ id, n: i + 1, state: states[id] ?? 'unknown' }))
}
export const isSetupStep = (v: unknown): v is SetupStepId => typeof v === 'string' && (SETUP_STEPS as readonly string[]).includes(v)

/** The step to show: the one in the address when this shop has it, else the first one still to do, else the last. */
export function openStep(steps: readonly FlowStep[], asked: unknown): SetupStepId {
  if (isSetupStep(asked) && steps.some((s) => s.id === asked)) return asked
  return (steps.find((s) => s.state !== 'done' && s.state !== 'noAccess') ?? steps.at(-1))?.id ?? 'whatsapp'
}
export const doneSteps = (steps: readonly FlowStep[]) => steps.filter((s) => s.state === 'done').length
export function afterStep(steps: readonly FlowStep[], id: SetupStepId): FlowStep | null {
  return steps[steps.findIndex((s) => s.id === id) + 1] ?? null
}

// ---- the first confirmed order (W52) ------------------------------------------------------------------------------------

export interface OrderMoment { id: 'arrived' | 'asked' | 'confirmed'; at: string; /** A person of the team did it, not the customer or the store. */ byTeam: boolean }
/** The three moments the page tells, from the order's history: it arrived, it was asked about, it was confirmed. Everything else is left out. */
export function orderMoments(events: readonly { type?: string; at?: string; actor_id?: string | null; data?: Record<string, unknown> | null }[]): OrderMoment[] {
  const list = events.filter((e) => !!e.at).sort((a, b) => Date.parse(a.at!) - Date.parse(b.at!))
  const found = [
    ['arrived', list.find((e) => e.type === 'created')],
    ['asked', list.find((e) => e.type === 'confirmation_sent')],
    ['confirmed', list.findLast((e) => e.type === 'status_changed' && e.data?.to === 'confirmed')],
  ] as const
  return found.flatMap(([id, e]) => (e ? [{ id, at: e.at!, byTeam: !!e.actor_id }] : [])).sort((a, b) => Date.parse(a.at) - Date.parse(b.at))
}

// ---- every way connecting WhatsApp can stop (W53) -----------------------------------------------------------------------

/** In the order the page lists them. `state-forged` and `onboarding-state-invalid` say the same: one row. */
export const PROBLEM_GROUPS: readonly { id: 'window' | 'number' | 'back' | 'ours'; codes: readonly string[] }[] = [
  { id: 'window', codes: ['onboarding-cancelled', 'popup-blocked', 'sdk-blocked', 'onboarding-token-invalid', 'onboarding-rejected'] },
  { id: 'number', codes: ['number-registered-elsewhere', 'number-connected-elsewhere', 'number-already-connected', 'plan-number-limit', 'number-limit'] },
  { id: 'back', codes: ['onboarding-expired', 'state-forged', 'state-missing', 'onboarding-closed'] },
  { id: 'ours', codes: ['email-not-verified', 'onboarding-provider-unavailable', 'onboarding-unavailable', 'network', 'server', 'unknown'] },
]
/** The row that explains a code (its twin's row for a code that shares one); null for a code no row has. */
export function problemRow(code: unknown): string | null {
  const c = code === 'onboarding-state-invalid' ? 'state-forged' : code
  return typeof c === 'string' && PROBLEM_GROUPS.some((g) => g.codes.includes(c)) ? c : null
}
export const problemAction = (code: string): FailureAction | 'account' => (code === 'email-not-verified' ? 'account' : ONBOARDING_FAILURES[code] ?? 'restart')
