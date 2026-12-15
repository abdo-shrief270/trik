import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  applyMention, applyQuickReply, bulkSummary, cleanShortcut, createHeartbeat, customUntil, filterPeople, filterQuickReplies, highlightParts,
  isInboxQueue, lastSeenMessageId, laterToday, mentionIds, mentionQuery, mergeNotes, narrowingCount, noteParts, othersPresent, parsePriorities,
  sameFilters, searchTerm, selectRange, slashQuery, snippetParts, snoozeBounds, stateFromFilters, TAG_COLORS, TAG_DOT, toggleTag, untilLabel, viewFilters, withNotes, isNoteMark,
  type InboxViewState,
} from '../../layers/inbox/utils/tools'
import { asEvent } from '../../app/utils/realtime'
import { toProblem } from '../../app/utils/problem'

const view = (over: Partial<InboxViewState> = {}): InboxViewState => ({ queue: 'open', tag: null, priority: [], unread: false, team: null, overdue: false, number: null, ...over })

describe('views and filters', () => {
  it('maps each queue to the list endpoint', () => {
    expect(viewFilters(view())).toEqual({ status: 'open' })
    expect(viewFilters(view({ queue: 'mine' }))).toEqual({ status: 'open', assignee: 'me' })
    expect(viewFilters(view({ queue: 'unassigned', unread: true }))).toEqual({ status: 'open', assignee: 'unassigned', unread: true })
    expect(viewFilters(view({ queue: 'mentions' }))).toEqual({ status: 'all', mentioned: true, snoozed: 'include' })
    expect(viewFilters(view({ queue: 'snoozed' }))).toEqual({ status: 'open', snoozed: 'only' })
    expect(viewFilters(view({ queue: 'closed', tag: 't1', priority: ['high', 'urgent'] }))).toEqual({ status: 'closed', tag: 't1', priority: 'urgent,high' })
  })

  it('a search from the default queue looks everywhere; from another queue it stays there', () => {
    expect(viewFilters(view(), 'منى')).toEqual({ status: 'all', snoozed: 'include', q: 'منى' })
    expect(viewFilters(view({ queue: 'mine' }), 'منى')).toEqual({ status: 'open', assignee: 'me', q: 'منى' })
  })

  it('a saved view comes back as the same view', () => {
    for (const s of [view(), view({ queue: 'mine', unread: true }), view({ queue: 'mentions' }), view({ queue: 'snoozed', tag: 't1' }), view({ queue: 'closed', priority: ['urgent', 'low'] })]) {
      expect(stateFromFilters(viewFilters(s)).state).toEqual(s)
    }
    expect(stateFromFilters({ status: 'open', q: '0101' })).toEqual({ state: view(), q: '0101' })
    expect(stateFromFilters(null).state).toEqual(view())
  })

  it('narrows by one WhatsApp number (#267), and a saved view keeps it', () => {
    expect(viewFilters(view({ number: 'num-2' }))).toEqual({ status: 'open', number: 'num-2' })
    expect(viewFilters(view()).number).toBeUndefined()
    expect(stateFromFilters({ status: 'open', number: 'num-2' }).state).toEqual(view({ number: 'num-2' }))
    expect(narrowingCount(view({ number: 'num-2', unread: true }))).toBe(2)
  })

  it('compares filter sets whatever their key order', () => {
    expect(sameFilters({ status: 'open', assignee: 'me' }, { assignee: 'me', status: 'open', unread: false })).toBe(true)
    expect(sameFilters({ status: 'open' }, { status: 'open', tag: 't' })).toBe(false)
  })

  it('reads queues and priorities from the URL, ignoring anything else', () => {
    expect(isInboxQueue('mentions')).toBe(true)
    expect(isInboxQueue('nope')).toBe(false)
    expect(parsePriorities('low,urgent,bogus')).toEqual(['urgent', 'low'])
    expect(parsePriorities(undefined)).toEqual([])
    expect(narrowingCount(view({ tag: 't', priority: ['high'], unread: true }))).toBe(3)
  })
})

describe('search', () => {
  it('sends 2 characters or more, with Western digits', () => {
    expect(searchTerm('م')).toBeNull()
    expect(searchTerm('  ')).toBeNull()
    expect(searchTerm('من')).toMatchObject({ q: 'من', kind: 'text', messages: false })
    expect(searchTerm(' منى  أحمد ')).toMatchObject({ q: 'منى أحمد', kind: 'text', messages: true })
    expect(searchTerm('٠١٠١٢٣')).toMatchObject({ q: '010123', kind: 'phone', messages: false, shortPhone: false })
    expect(searchTerm('+20 10')).toMatchObject({ kind: 'phone', shortPhone: false })
    expect(searchTerm('٠١٠')).toMatchObject({ q: '010', shortPhone: true })
    expect(searchTerm('x'.repeat(150))?.q).toHaveLength(100)
  })

  it('marks the match, across Arabic letter forms, case and digits', () => {
    expect(highlightParts('منى أحمد', 'احمد')).toEqual([{ text: 'منى ' }, { text: 'أحمد', hit: true }])
    expect(highlightParts('Mona Ahmed', 'mona')).toEqual([{ text: 'Mona', hit: true }, { text: ' Ahmed' }])
    expect(highlightParts('طلب ١٠٤٨ جاهز', '1048')).toEqual([{ text: 'طلب ' }, { text: '١٠٤٨', hit: true }, { text: ' جاهز' }])
    expect(highlightParts('no match', 'zzz')).toEqual([{ text: 'no match' }])
    expect(highlightParts('plain', '')).toEqual([{ text: 'plain' }])
    expect(highlightParts('<b>x</b>', 'b')).toContainEqual({ text: 'b', hit: true }) // text in, text out: nothing is HTML
  })
})

describe('mentions', () => {
  const team = [{ id: 'u1', name: 'Sara Mahmoud' }, { id: 'u2', name: 'Sara' }, { id: 'u3', name: 'كريم عبد الله' }, { id: 'me', name: 'Abdo' }]

  it('finds the @ being typed at the caret', () => {
    expect(mentionQuery('ask @Sa', 7)).toEqual({ start: 4, query: 'Sa' })
    expect(mentionQuery('@', 1)).toEqual({ start: 0, query: '' })
    expect(mentionQuery('@Sara Mah', 9)).toEqual({ start: 0, query: 'Sara Mah' })
    expect(mentionQuery('mail a@b.c', 10)).toBeNull() // not after a space
    expect(mentionQuery('@Sara\nnext', 10)).toBeNull()
    expect(mentionQuery('@ nobody', 8)).toBeNull()
    expect(mentionQuery('no at here', 5)).toBeNull()
  })

  it('offers the team without yourself, names that start with the query first', () => {
    expect(filterPeople(team, '', 'me').map((p) => p.id)).toEqual(['u1', 'u2', 'u3'])
    expect(filterPeople(team, 'sara', 'me').map((p) => p.id)).toEqual(['u1', 'u2'])
    expect(filterPeople(team, 'عبد', 'me').map((p) => p.id)).toEqual(['u3'])
    expect(filterPeople(team, 'zz', 'me')).toEqual([])
  })

  it('puts the name where the query was and moves the caret after it', () => {
    expect(applyMention('ask @Sa please', 4, 7, 'Sara Mahmoud')).toEqual({ text: 'ask @Sara Mahmoud please', caret: 18 })
    expect(applyMention('@', 0, 1, 'Sara')).toEqual({ text: '@Sara ', caret: 6 })
  })

  it('mentions exactly the people whose @Name is still in the note', () => {
    expect(mentionIds('@Sara Mahmoud راجعي العنوان', team)).toEqual(['u1'])
    expect(mentionIds('@Sara and @كريم عبد الله', team)).toEqual(['u2', 'u3'])
    expect(mentionIds('Sara without the sign, mail@Sara', team)).toEqual([])
    expect(mentionIds('@Saraa is someone else', team)).toEqual([])
    expect(mentionIds('@Abdo', team)).toEqual(['me']) // the API drops yourself
  })

  it('two people with one name: the one picked from the list', () => {
    const twins = [{ id: 'a', name: 'Omar' }, { id: 'b', name: 'Omar' }]
    expect(mentionIds('@Omar', twins)).toEqual(['a'])
    expect(mentionIds('@Omar', twins, ['b'])).toEqual(['b'])
  })

  it('never more than 10', () => {
    const many = Array.from({ length: 14 }, (_, i) => ({ id: `u${i}`, name: `P${String.fromCharCode(65 + i)}x` }))
    expect(mentionIds(many.map((p) => `@${p.name}`).join(' '), many)).toHaveLength(10)
  })

  it('cuts a note at its mentions and leaves the rest as text', () => {
    expect(noteParts('@Sara Mahmoud راجعي <script>', [team[0]!])).toEqual([{ text: '@Sara Mahmoud', mention: true }, { text: ' راجعي <script>' }])
    expect(noteParts('no mention', team)).toEqual([{ text: 'no mention' }])
  })
})

describe('notes in the timeline', () => {
  const m = (id: string, at: string) => ({ id, created_at: at })
  it('sit between the messages by time, newest first', () => {
    const out = withNotes([m('m3', '2026-12-14T10:03:00Z'), m('m1', '2026-12-14T10:01:00Z')], [m('n1', '2026-12-14T10:02:00Z')])
    expect(out.map((e) => e.id)).toEqual(['m3', 'note-n1', 'm1'])
    expect(isNoteMark(out[1])).toBe(true)
    expect(isNoteMark(out[0])).toBe(false)
  })

  it('a refresh replaces the notes of its span and keeps older ones', () => {
    const loaded = [m('n3', '2026-12-14T10:00:00Z'), m('n2', '2026-12-14T09:00:00Z'), m('n1', '2026-12-10T09:00:00Z')]
    // n2 was deleted, n3 edited, n4 is new; the page starts at 08:00 on the 14th
    const fresh = [m('n4', '2026-12-14T11:00:00Z'), { ...m('n3', '2026-12-14T10:00:00Z'), body: 'edited' }]
    expect(mergeNotes(loaded, fresh, '2026-12-14T08:00:00Z').map((n) => n.id)).toEqual(['n4', 'n3', 'n1'])
    // the page is the whole conversation: nothing older survives
    expect(mergeNotes(loaded, fresh, null).map((n) => n.id)).toEqual(['n4', 'n3'])
  })
})

describe('quick replies', () => {
  const list = [
    { id: 'a', title: 'Delivery times', shortcut: 'shipping', usage_count: 4 },
    { id: 'b', title: 'Shipping to Alexandria', shortcut: 'alex', usage_count: 9 },
    { id: 'c', title: 'شكراً', shortcut: 'شكر', usage_count: 1 },
    { id: 'd', title: 'Thanks', shortcut: 'ship-thanks', usage_count: 7 },
  ]

  it('opens on a / at the start or after a space, never inside a word or a link', () => {
    expect(slashQuery('/', 1)).toEqual({ start: 0, query: '' })
    expect(slashQuery('/ship', 5)).toEqual({ start: 0, query: 'ship' })
    expect(slashQuery('hello /th', 9)).toEqual({ start: 6, query: 'th' })
    expect(slashQuery('line\n/شك', 8)).toEqual({ start: 5, query: 'شك' })
    expect(slashQuery('https://x.test', 14)).toBeNull()
    expect(slashQuery('12/5', 4)).toBeNull()
    expect(slashQuery('/ship now', 9)).toBeNull() // a space ends it
  })

  it('lists shortcuts that start with the query, most used first, then titles that hold it', () => {
    expect(filterQuickReplies(list, '').map((r) => r.id)).toEqual(['b', 'd', 'a', 'c'])
    expect(filterQuickReplies(list, 'ship').map((r) => r.id)).toEqual(['d', 'a', 'b'])
    expect(filterQuickReplies(list, 'شك').map((r) => r.id)).toEqual(['c'])
    expect(filterQuickReplies(list, 'zzz')).toEqual([])
  })

  it('inserts the filled-in text where /shortcut was, ready to edit', () => {
    expect(applyQuickReply('/ship', 0, 5, 'Your order ships tomorrow.')).toEqual({ text: 'Your order ships tomorrow.', caret: 26 })
    expect(applyQuickReply('أهلاً /th وشكراً', 6, 9, 'Thanks!')).toEqual({ text: 'أهلاً Thanks! وشكراً', caret: 13 })
  })

  it('cleans a shortcut as the API keeps it', () => {
    expect(cleanShortcut('/Shipping')).toBe('shipping')
    expect(cleanShortcut(' شكر_1 ')).toBe('شكر_1')
    expect(cleanShortcut('two words')).toBeNull()
    expect(cleanShortcut('')).toBeNull()
    expect(cleanShortcut('x'.repeat(33))).toBeNull()
  })
})

describe('presence heartbeat', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('beats at once and every 10 seconds, and says "left" when the conversation closes', () => {
    const sent: [string, string][] = []
    const heart = createHeartbeat((c, s) => sent.push([c, s]))
    heart.open('c1')
    expect(sent).toEqual([['c1', 'viewing']])
    vi.advanceTimersByTime(25_000)
    expect(sent).toEqual([['c1', 'viewing'], ['c1', 'viewing'], ['c1', 'viewing']])
    heart.close()
    expect(sent.at(-1)).toEqual(['c1', 'left'])
    vi.advanceTimersByTime(60_000)
    expect(sent).toHaveLength(4) // nothing after leaving
    heart.close()
    expect(sent).toHaveLength(4) // and "left" only once
  })

  it('switching conversations leaves the first and joins the second', () => {
    const sent: [string, string][] = []
    const heart = createHeartbeat((c, s) => sent.push([c, s]))
    heart.open('c1')
    heart.open('c1') // the same one again: no second beat
    heart.open('c2')
    expect(sent).toEqual([['c1', 'viewing'], ['c1', 'left'], ['c2', 'viewing']])
    vi.advanceTimersByTime(10_000)
    expect(sent.at(-1)).toEqual(['c2', 'viewing'])
    heart.open(null)
    expect(sent.at(-1)).toEqual(['c2', 'left'])
  })

  it('typing is sent at once, and each beat carries the current state', () => {
    const sent: [string, string][] = []
    const heart = createHeartbeat((c, s) => sent.push([c, s]))
    heart.setTyping(true) // nothing open: ignored
    heart.open('c1')
    heart.setTyping(true)
    heart.setTyping(true)
    expect(sent).toEqual([['c1', 'viewing'], ['c1', 'typing']])
    vi.advanceTimersByTime(10_000)
    expect(sent.at(-1)).toEqual(['c1', 'typing'])
    heart.setTyping(false)
    expect(sent.at(-1)).toEqual(['c1', 'viewing'])
  })

  it('pauses while the tab is hidden: "left" once, no beats, back at once when visible', () => {
    const sent: [string, string][] = []
    const heart = createHeartbeat((c, s) => sent.push([c, s]))
    heart.open('c1')
    heart.setVisible(false)
    expect(sent).toEqual([['c1', 'viewing'], ['c1', 'left']])
    vi.advanceTimersByTime(40_000)
    expect(sent).toHaveLength(2)
    heart.setVisible(true)
    expect(sent.at(-1)).toEqual(['c1', 'viewing'])
    // a conversation opened in a hidden tab waits until the tab shows
    heart.setVisible(false)
    heart.open('c2')
    expect(sent.at(-1)).toEqual(['c1', 'left'])
    heart.setVisible(true)
    expect(sent.at(-1)).toEqual(['c2', 'viewing'])
  })

  it('lists the others who are here, not yourself and not the expired', () => {
    const now = Date.parse('2026-12-14T10:00:00Z')
    const at = (s: number) => new Date(now + s * 1000).toISOString()
    expect(othersPresent([
      { user_id: 'me', state: 'typing', expires_at: at(20) },
      { user_id: 'sara', state: 'typing', expires_at: at(12) },
      { user_id: 'karim', state: 'viewing', expires_at: at(5) },
      { user_id: 'gone', state: 'viewing', expires_at: at(-1) },
    ], 'me', now)).toEqual({ typing: ['sara'], viewing: ['karim'] })
  })

  it('the reply guard sends the newest message the server knows', () => {
    expect(lastSeenMessageId([{ id: 'local-1', local: {} }, { id: 'm2' }, { id: 'm1' }])).toBe('m2')
    expect(lastSeenMessageId([])).toBeUndefined()
  })

  it('keeps the newer reply of a 409 conversation-changed', () => {
    const p = toProblem(409, { code: 'conversation-changed', message: { id: 'm9', sent_by: 'u1', content: { text: { body: 'تم' } } } })
    expect(p.message).toMatchObject({ id: 'm9', sent_by: 'u1' })
    expect(toProblem(409, { code: 'conversation-changed', message: 'text' }).message).toBeUndefined()
  })
})

describe('tags', () => {
  it('every palette colour has a token, and none is lime', () => {
    for (const c of TAG_COLORS) {
      expect(TAG_DOT[c], c).toMatch(/^bg-[a-z-]+$/)
      expect(TAG_DOT[c]).not.toContain('lime')
    }
    expect(new Set(Object.values(TAG_DOT)).size).toBe(TAG_COLORS.length)
  })

  it('ticks on and off, up to 10', () => {
    expect(toggleTag(['a'], 'b')).toEqual(['a', 'b'])
    expect(toggleTag(['a', 'b'], 'a')).toEqual(['b'])
    const ten = Array.from({ length: 10 }, (_, i) => `t${i}`)
    expect(toggleTag(ten, 'x')).toEqual(ten)
  })
})

describe('snooze', () => {
  it('"later today" is three hours on, on the hour, while that is still today in the workspace', () => {
    // 10:20 in Cairo (UTC+2) → 14:00 Cairo
    expect(laterToday(new Date('2026-12-14T08:20:00Z'), 'Africa/Cairo')).toBe('2026-12-14T12:00:00.000Z')
    // 20:30 in Cairo → would be midnight: not today any more
    expect(laterToday(new Date('2026-12-14T18:30:00Z'), 'Africa/Cairo')).toBeNull()
    // the browser's zone plays no part: the same instant in Riyadh (UTC+3) is 11:20 → 15:00
    expect(laterToday(new Date('2026-12-14T08:20:00Z'), 'Asia/Riyadh')).toBe('2026-12-14T12:00:00.000Z')
    // never at or after 22:00: 17:10 in Cairo → 21:00 is the last one offered; 18:10 → 22:00 is not
    expect(laterToday(new Date('2026-12-14T15:10:00Z'), 'Africa/Cairo')).toBe('2026-12-14T19:00:00.000Z')
    expect(laterToday(new Date('2026-12-14T16:10:00Z'), 'Africa/Cairo')).toBeNull()
    expect(laterToday(new Date('2026-12-14T16:00:00Z'), 'Africa/Cairo')).toBe('2026-12-14T19:00:00.000Z')
  })

  it('a search snippet is printed as text parts, the match marked', () => {
    expect(snippetParts({ before: '…عايزة أغير ', text: 'العنوان', after: ' لو سمحت…' })).toEqual([{ text: '…عايزة أغير ' }, { text: 'العنوان', hit: true }, { text: ' لو سمحت…' }])
    expect(snippetParts({ before: '', text: 'refund', after: '' })).toEqual([{ text: 'refund', hit: true }])
    // one line: line breaks and runs of spaces collapse; markup stays text
    expect(snippetParts({ before: 'line one\n\nline  two ', text: '<b>x</b>', after: '\nnext ' })).toEqual([{ text: 'line one line two ' }, { text: '<b>x</b>', hit: true }, { text: ' next' }])
    expect(snippetParts(null)).toEqual([])
    expect(snippetParts({ before: 'a', text: '', after: 'b' })).toEqual([])
    expect(snippetParts({ text: 'x' })).toEqual([{ text: 'x', hit: true }])
  })

  it('a custom time is sent without an offset, so the API reads it in the workspace zone', () => {
    const bounds = snoozeBounds(new Date('2026-12-14T08:20:00Z'), 'Africa/Cairo')
    expect(bounds.min).toBe('2026-12-14T10:22')
    expect(customUntil('2026-12-15T09:00', bounds)).toBe('2026-12-15T09:00:00')
    expect(customUntil('2026-12-14T10:00', bounds)).toBeNull() // in the past
    expect(customUntil('2027-06-01T09:00', bounds)).toBeNull() // more than 90 days
    expect(customUntil('2026-02-30T09:00', bounds)).toBeNull()
    expect(customUntil('', bounds)).toBeNull()
  })

  it('labels the end of a snooze on the workspace clock, in Western digits', () => {
    const now = new Date('2026-12-14T08:00:00Z')
    expect(untilLabel('2026-12-14T15:00:00Z', 'en', 'Africa/Cairo', now)).toBe('17:00')
    expect(untilLabel('2026-12-15T07:00:00Z', 'ar', 'Africa/Cairo', now)).toMatch(/^15 .+ 09:00/)
    expect(untilLabel('2026-12-15T07:00:00Z', 'ar', 'Africa/Cairo', now)).not.toMatch(/[٠-٩]/)
    expect(untilLabel(null, 'en', 'Africa/Cairo')).toBe('')
  })
})

describe('bulk actions', () => {
  it('counts each outcome, errors by their code', () => {
    const results = [
      ...Array.from({ length: 18 }, () => ({ result: 'ok' })),
      { result: 'unchanged' }, { result: 'unchanged' },
      { result: 'not_found' },
      { result: 'error', code: 'cannot-assign' }, { result: 'error', code: 'cannot-assign' }, { result: 'error' },
    ]
    expect(bulkSummary(results)).toEqual({ done: 18, unchanged: 2, notFound: 1, failed: 3, errors: { 'cannot-assign': 2, unknown: 1 } })
    expect(bulkSummary([])).toEqual({ done: 0, unchanged: 0, notFound: 0, failed: 0, errors: {} })
  })

  it('shift-click takes the rows in between, in either direction', () => {
    const ids = ['a', 'b', 'c', 'd', 'e']
    expect(selectRange(ids, 'b', 'd')).toEqual(['b', 'c', 'd'])
    expect(selectRange(ids, 'd', 'a')).toEqual(['a', 'b', 'c', 'd'])
    expect(selectRange(ids, null, 'c')).toEqual(['c'])
    expect(selectRange(ids, 'gone', 'c')).toEqual(['c'])
    expect(selectRange(ids, 'a', 'gone')).toEqual([])
  })
})

describe('live events of the inbox tools', () => {
  it('recognises notes, mentions, presence, tags and the end of a snooze', () => {
    for (const type of ['note.created', 'note.updated', 'note.deleted', 'tags.updated', 'mention.created', 'conversation.snooze_ended']) expect(asEvent({ type })?.type).toBe(type)
    expect(asEvent({ type: 'presence.updated', conversation_id: 'c', viewers: [] })?.type).toBe('presence.updated')
    expect(asEvent({ type: 'presence.updated', conversation_id: 'c' })).toBeNull() // its viewers are used as data
  })
})
