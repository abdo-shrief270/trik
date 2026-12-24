/** Where an order is on the confirmation ladder, as the four small steps of its row (W3, W8). Pure; tested in tests/unit/ladder.spec.ts. */
import type { components } from '~/types/api'

export type Ladder = components['schemas']['ConfirmationLadder']
export const LADDER_STEPS = ['whatsapp', 'reminder', 'call', 'sms'] as const
export type LadderStep = (typeof LADDER_STEPS)[number]
/** `done`: happened; `now`: where it stands; `problem`: it did not work; `next`: not yet. */
export type LadderState = 'done' | 'now' | 'problem' | 'next'

/** The reasons that say the customer could not be reached on WhatsApp. */
const NOT_REACHED = ['send_failed', 'no_number', 'not_on_whatsapp', 'invalid_number']

/**
 * The four steps of an order: WhatsApp, reminder, call, SMS. Only what the API said happened is drawn as done. An order
 * that waits for the customer's address, change or deposit was answered: its messages are done and no step is running.
 * Null for an order that was never asked and is not in the call queue.
 */
export function ladderSteps(l: Ladder | null | undefined): { id: LadderStep; state: LadderState }[] | null {
  if (!l) return null
  const failed = NOT_REACHED.includes(l.reason ?? '')
  const steps: Record<LadderStep, LadderState> = {
    whatsapp: l.messages_sent > 0 ? 'done' : 'next',
    reminder: l.reminders_sent > 0 ? 'done' : 'next',
    call: 'next',
    sms: 'next',
  }
  if (failed) steps.whatsapp = 'problem'
  // failed and waiting: no number to send from yet, it is tried again
  if (l.step === 'waiting' || l.step === 'whatsapp') steps.whatsapp = failed ? 'problem' : 'now'
  else if (l.step === 'reminder') steps.reminder = 'now'
  else if (l.step === 'call') steps.call = 'now'
  else if (l.step === 'sms') steps.sms = 'now'
  return LADDER_STEPS.map((id) => ({ id, state: steps[id] }))
}
