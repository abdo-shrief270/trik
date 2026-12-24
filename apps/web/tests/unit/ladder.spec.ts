import { describe, expect, it } from 'vitest'
import { ladderSteps, type Ladder } from '../../layers/confirmations/utils/ladder'

const ladder = (over: Partial<Ladder>): Ladder => ({ step: 'whatsapp', status: 'sent', reason: null, messages_sent: 1, reminders_sent: 0, max_reminders: 2, next_at: null, ...over })
const states = (over: Partial<Ladder>) => ladderSteps(ladder(over))!.map((s) => s.state)

describe('the ladder on a board row', () => {
  it('shows nothing for an order that was never asked', () => {
    expect(ladderSteps(null)).toBeNull()
    expect(ladderSteps(undefined)).toBeNull()
  })
  it('marks where it stands, and only what happened as done', () => {
    expect(states({ step: 'waiting', messages_sent: 0 })).toEqual(['now', 'next', 'next', 'next'])
    expect(states({})).toEqual(['now', 'next', 'next', 'next'])
    expect(states({ step: 'reminder', reminders_sent: 1 })).toEqual(['done', 'now', 'next', 'next'])
    expect(states({ step: 'call', reminders_sent: 2 })).toEqual(['done', 'done', 'now', 'next'])
    expect(states({ step: 'call' })).toEqual(['done', 'next', 'now', 'next'])
    expect(states({ step: 'sms', reason: 'not_on_whatsapp', messages_sent: 0 })).toEqual(['problem', 'next', 'next', 'now'])
  })
  it('nothing is running while the customer owes an answer, or when it is over', () => {
    for (const step of ['address', 'change', 'deposit', 'done'] as const) expect(states({ step, reminders_sent: 1 })).toEqual(['done', 'done', 'next', 'next'])
  })
  it('says WhatsApp did not reach them', () => {
    expect(states({ step: 'call', reason: 'send_failed', messages_sent: 1 })).toEqual(['problem', 'next', 'now', 'next'])
    expect(states({ step: 'waiting', reason: 'no_number', messages_sent: 0 })).toEqual(['problem', 'next', 'next', 'next']) // tried again
    expect(states({ step: 'stopped', messages_sent: 0, reason: null })).toEqual(['next', 'next', 'next', 'next'])
  })
})
