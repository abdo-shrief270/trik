import { describe, expect, it } from 'vitest'
import {
  LIST_FIELDS, fieldPatch, narrowingCount, queuePatch, sameView, savableFilters, stateFromFilters, viewFilters, viewFromQuery, viewQuery, wholeQueue,
  type InboxViewState, type ViewField,
} from '../../layers/inbox/utils/tools'

// The owner's complaint: WhatsApp and one more filter could not be on together. Every press goes through the address,
// as on the screen.
const press = (s: InboxViewState, field: ViewField, value: string) => viewFromQuery(viewQuery({ ...s, ...fieldPatch(s, field, value) }))
const queue = (s: InboxViewState, q: InboxViewState['queue']) => viewFromQuery(viewQuery({ ...s, ...queuePatch(q) }))

describe('the inbox filters add up', () => {
  it('WhatsApp, awaiting confirmation, a teammate and a queue are on together', () => {
    let s = press(press(press(wholeQueue(), 'channel', 'whatsapp'), 'order', 'awaiting_confirmation'), 'assignee', 'u-karim')
    expect(viewFilters(s)).toEqual({ status: 'open', channel: 'whatsapp', order: 'awaiting_confirmation', assignee: 'u-karim' })
    s = queue(s, 'snoozed')
    expect(viewFilters(s)).toEqual({ status: 'open', snoozed: 'only', channel: 'whatsapp', order: 'awaiting_confirmation', assignee: 'u-karim' })
    s = press(press(press(s, 'tag', 't1'), 'team', 'none'), 'priority', 'urgent')
    expect(viewFilters(s)).toMatchObject({ tag: 't1', team: 'none', priority: 'urgent', channel: 'whatsapp', order: 'awaiting_confirmation', assignee: 'u-karim' })
    expect(narrowingCount(s)).toBe(6)
  })

  it('a second press takes one off and leaves the others', () => {
    const s = press(press(wholeQueue('closed'), 'channel', 'whatsapp'), 'order', 'no_reply')
    expect(press(s, 'order', 'no_reply')).toEqual({ ...wholeQueue('closed'), channel: ['whatsapp'] })
    expect(press(press(s, 'channel', 'whatsapp'), 'order', 'no_reply')).toEqual(wholeQueue('closed'))
  })

  it('several values where the API takes a list; elsewhere another one replaces the first', () => {
    expect(press(press(wholeQueue(), 'channel', 'whatsapp'), 'channel', 'instagram').channel).toEqual(['whatsapp', 'instagram'])
    expect(press(press(wholeQueue(), 'priority', 'low'), 'priority', 'urgent').priority).toEqual(['urgent', 'low'])
    for (const field of ['number', 'assignee', 'team', 'tag'] as const) {
      expect(LIST_FIELDS, field).not.toContain(field)
      expect(press(press(wholeQueue(), field, 'a'), field, 'b')[field]).toEqual(['b'])
    }
    expect(press(press(wholeQueue(), 'order', 'no_reply'), 'order', 'high_risk').order).toEqual(['high_risk'])
  })

  it('an address with more values than the API takes keeps the first: the list would be refused', () => {
    expect(viewFromQuery({ tag: 't1,t2', as: 'u1,u2', or: 'no_reply,high_risk' })).toEqual({ ...wholeQueue(), tag: ['t1'], assignee: ['u1'], order: ['no_reply'] })
  })
})

describe('what can\'t both be true: the last press wins', () => {
  it('a teammate with "Assigned to me" or "Unassigned"', () => {
    for (const q of ['mine', 'unassigned'] as const) {
      const s = press({ ...wholeQueue(q), tag: ['t1'] }, 'assignee', 'u1')
      expect(s).toEqual({ ...wholeQueue('open'), tag: ['t1'], assignee: ['u1'] })
      expect(queue(s, q)).toEqual({ ...wholeQueue(q), tag: ['t1'] })
    }
    // any other queue keeps the teammate
    expect(queue({ ...wholeQueue(), assignee: ['u1'] }, 'closed').assignee).toEqual(['u1'])
    expect(press(wholeQueue('closed'), 'assignee', 'u1').queue).toBe('closed')
  })
  it('a WhatsApp number with another channel', () => {
    const number = press(press(wholeQueue(), 'channel', 'instagram'), 'number', 'n1')
    expect(number).toMatchObject({ number: ['n1'], channel: [] })
    expect(press(number, 'channel', 'whatsapp')).toMatchObject({ number: ['n1'], channel: ['whatsapp'] })
    expect(press(number, 'channel', 'messenger')).toMatchObject({ number: [], channel: ['messenger'] })
  })
})

describe('old links and saved views', () => {
  it('links made before still open the same list', () => {
    expect(viewFilters(viewFromQuery({ f: 'open', or: 'awaiting_confirmation' }))).toEqual({ status: 'open', order: 'awaiting_confirmation' })
    expect(viewFilters(viewFromQuery({ f: 'open', num: 'n1', tag: 't1', team: 'none', as: 'u1', pr: 'high,urgent', un: '1', od: '1', ch: 'instagram' }))).toEqual({
      status: 'open', number: 'n1', tag: 't1', team: 'none', assignee: 'u1', priority: 'urgent,high', unread: true, overdue: true, channel: 'instagram',
    })
    expect(viewFilters(viewFromQuery({ f: 'mine', as: 'u1' }))).toEqual({ status: 'open', assignee: 'me' })
  })
  it('a view saved before opens as it was, and one saved now holds several filters', () => {
    const old = { status: 'open' as const, tag: 't1', assignee: 'u1', number: 'n1' }
    expect(viewFilters(viewFromQuery(viewQuery(stateFromFilters(old).state)))).toEqual(old)
    const s: InboxViewState = { ...wholeQueue('snoozed'), order: ['no_reply'], assignee: ['u1'], tag: ['t1'], unread: true }
    expect(viewFromQuery(viewQuery(stateFromFilters(savableFilters(viewFilters(s))).state))).toEqual(s)
  })
  it('a view is not the list on screen while a channel narrows it: no view keeps the channel', () => {
    const saved = { filters: { status: 'open' as const, tag: 't1' } }
    const s: InboxViewState = { ...wholeQueue(), tag: ['t1'] }
    expect(sameView(saved, viewFilters(s))).toBe(true)
    expect(sameView(saved, viewFilters({ ...s, channel: ['whatsapp'] }))).toBe(false)
  })
})
