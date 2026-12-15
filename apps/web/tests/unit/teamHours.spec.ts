import { describe, expect, it } from 'vitest'
import {
  WEEKDAYS, applyAgentEvent, cleanClosures, cleanWeek, closureErrors, closurePast, copyChanges, copyDay, dayErrors, emptyWeek, joinMinutes, loadOf, messageError, nextRange, openNow,
  sortAgents, splitMinutes, timeOptions, toMinutes, toWeek, weekEmpty, weekValid, wholeNumber, zoneNow,
} from '../../layers/settings/utils/teamHours'
import { dueState, narrowingCount, stateFromFilters, viewFilters, waitParts } from '../../layers/inbox/utils/tools'
import { matchesConversation } from '../../layers/inbox/utils/inbox'
import { formatPhone, isMaskedPhone } from '../../layers/ui/utils/format'
import { responsePeriod, secondsLabel } from '../../layers/analytics/utils/results'
import { settingsNav, settingsSection } from '../../app/utils/shell'
import { helpTopicForPath } from '../../app/utils/help'

describe('the hours editor: times', () => {
  it('reads HH:MM, with 24:00 as the end of the day', () => {
    expect(toMinutes('09:30')).toBe(570)
    expect(toMinutes('00:00')).toBe(0)
    expect(toMinutes('24:00')).toBe(1440)
    for (const bad of ['24:30', '25:00', '9:30', '09:60', '', 'abc', null, undefined]) expect(toMinutes(bad), String(bad)).toBeNull()
  })

  it('offers every half hour: starts from 00:00, ends up to 24:00, and keeps an odd saved time', () => {
    expect(timeOptions()).toHaveLength(48)
    expect(timeOptions()[0]).toBe('00:00')
    expect(timeOptions().at(-1)).toBe('23:30')
    expect(timeOptions(true)[0]).toBe('00:30')
    expect(timeOptions(true).at(-1)).toBe('24:00')
    const odd = timeOptions(false, '09:15')
    expect(odd).toHaveLength(49)
    expect(odd.indexOf('09:15')).toBe(odd.indexOf('09:00') + 1)
    expect(timeOptions(false, 'nope')).toHaveLength(48)
  })
})

describe('the hours editor: validation', () => {
  it('accepts a split day and ranges that touch', () => {
    expect(dayErrors([{ from: '10:00', to: '14:00' }, { from: '17:00', to: '22:00' }])).toEqual([null, null])
    expect(dayErrors([{ from: '09:00', to: '13:00' }, { from: '13:00', to: '24:00' }])).toEqual([null, null])
    expect(dayErrors([])).toEqual([])
  })

  it('rejects an end that is not after its start', () => {
    expect(dayErrors([{ from: '17:00', to: '09:00' }])).toEqual(['order'])
    expect(dayErrors([{ from: '09:00', to: '09:00' }])).toEqual(['order'])
  })

  it('rejects overlapping ranges, marking the later one', () => {
    expect(dayErrors([{ from: '09:00', to: '13:00' }, { from: '12:30', to: '18:00' }])).toEqual([null, 'overlap'])
    expect(dayErrors([{ from: '12:00', to: '18:00' }, { from: '09:00', to: '13:00' }])).toEqual([null, 'overlap'])
    expect(dayErrors([{ from: '09:00', to: '18:00' }, { from: '10:00', to: '11:00' }])).toEqual([null, 'overlap'])
  })

  it('rejects a time that is not one (a start at 24:00 too)', () => {
    expect(dayErrors([{ from: '', to: '10:00' }])).toEqual(['format'])
    expect(dayErrors([{ from: '24:00', to: '24:00' }])).toEqual(['format'])
    expect(dayErrors([{ from: '9', to: '10:00' }])).toEqual(['format'])
  })

  it('a week is valid when every day is, with at most four ranges a day', () => {
    const week = toWeek({ sat: [{ from: '09:00', to: '17:00' }] })
    expect(weekValid(week)).toBe(true)
    expect(weekEmpty(week)).toBe(false)
    expect(weekEmpty(emptyWeek())).toBe(true)
    expect(weekValid(emptyWeek())).toBe(true)
    expect(weekValid({ ...week, sun: [{ from: '10:00', to: '09:00' }] })).toBe(false)
    const five = Array.from({ length: 5 }, (_, i) => ({ from: `0${i * 2}:00`, to: `0${i * 2 + 1}:00` }))
    expect(dayErrors(five).every((e) => !e)).toBe(true)
    expect(weekValid({ ...week, mon: five })).toBe(false)
  })

  it('lists every day (Saturday first) and sends each day earliest first', () => {
    expect(WEEKDAYS[0]).toBe('sat')
    expect(Object.keys(toWeek(null))).toEqual([...WEEKDAYS])
    const sent = cleanWeek(toWeek({ mon: [{ from: '17:00', to: '22:00' }, { from: '10:00', to: '14:00' }] }))
    expect(sent.mon).toEqual([{ from: '10:00', to: '14:00' }, { from: '17:00', to: '22:00' }])
    expect(sent.tue).toEqual([])
  })

  it('adds hours after the last range, and stops when the day is full', () => {
    expect(nextRange([])).toEqual({ from: '09:00', to: '17:00' })
    expect(nextRange([{ from: '09:00', to: '13:00' }])).toEqual({ from: '14:00', to: '18:00' })
    expect(nextRange([{ from: '09:00', to: '22:00' }])).toEqual({ from: '23:00', to: '24:00' })
    expect(nextRange([{ from: '09:00', to: '24:00' }])).toBeNull()
    expect(nextRange(Array.from({ length: 4 }, () => ({ from: '01:00', to: '02:00' })))).toBeNull()
    const added = nextRange([{ from: '09:00', to: '13:00' }])!
    expect(dayErrors([{ from: '09:00', to: '13:00' }, added])).toEqual([null, null])
  })

  it('copies one day to all the others without sharing objects', () => {
    const week = toWeek({ sat: [{ from: '10:00', to: '18:00' }] })
    const all = copyDay(week, 'sat')
    for (const d of WEEKDAYS) expect(all[d]).toEqual([{ from: '10:00', to: '18:00' }])
    expect(all.sun[0]).not.toBe(all.sat[0])
    expect(week.sun).toEqual([])
  })

  it('counts the days a copy would change, so it asks only when it replaces something', () => {
    const week = toWeek({ sat: [{ from: '10:00', to: '18:00' }], sun: [{ from: '10:00', to: '18:00' }], mon: [{ from: '09:00', to: '17:00' }] })
    expect(copyChanges(week, 'sat')).toBe(5) // mon differs, four days are closed
    expect(copyChanges(copyDay(week, 'sat'), 'mon')).toBe(0)
    expect(copyChanges(week, 'tue')).toBe(3) // a closed day closes the three open ones
  })

  it('an agent row follows agent.status_changed: status, load and the capacity that applies', () => {
    const agent = { user_id: 'u1', status: 'online' as 'online' | 'away' | 'offline', status_source: 'manual', status_changed_at: null as string | null, open_conversations: 4, capacity: null, effective_capacity: 10 as number | null }
    const at = '2026-12-14T10:00:00Z'
    expect(applyAgentEvent(agent, { status: 'away', source: 'auto', at, open_count: 6, capacity: 8 })).toEqual({ ...agent, status: 'away', status_source: 'auto', status_changed_at: at, open_conversations: 6, effective_capacity: 8 })
    // no limit any more
    expect(applyAgentEvent(agent, { status: 'online', source: 'manual', at, open_count: 0, capacity: null }).effective_capacity).toBeNull()
    // an older API (or a payload we don't trust): the status only
    expect(applyAgentEvent(agent, { status: 'offline', source: 'manual', at })).toEqual({ ...agent, status: 'offline', status_changed_at: at })
    expect(applyAgentEvent(agent, { status: 'offline', source: 'manual', at, open_count: '7', capacity: -2 })).toEqual({ ...agent, status: 'offline', status_changed_at: at })
    expect(agent.status).toBe('online')
  })
})

describe('open now', () => {
  // Monday 14 December 2026, 12:00 in Cairo (UTC+2)
  const noon = new Date('2026-12-14T10:00:00Z')
  const week = toWeek({ mon: [{ from: '09:00', to: '17:00' }] })

  it('reads the weekday and time where the workspace is', () => {
    expect(zoneNow('Africa/Cairo', noon)).toEqual({ day: 'mon', minutes: 720, date: '2026-12-14' })
    expect(zoneNow('Asia/Riyadh', new Date('2026-12-14T21:30:00Z'))).toEqual({ day: 'tue', minutes: 30, date: '2026-12-15' })
    expect(zoneNow('Not/AZone', noon).day).toBe('mon')
  })

  it('is always open with hours off; else follows the ranges (end excluded) and the closures', () => {
    expect(openNow(false, emptyWeek(), [], 'Africa/Cairo', noon)).toBe(true)
    expect(openNow(true, week, [], 'Africa/Cairo', noon)).toBe(true)
    expect(openNow(true, week, [], 'Africa/Cairo', new Date('2026-12-14T15:00:00Z'))).toBe(false) // 17:00 sharp
    expect(openNow(true, week, [], 'Africa/Cairo', new Date('2026-12-15T10:00:00Z'))).toBe(false) // Tuesday
    expect(openNow(true, week, [{ from: '2026-12-14' }], 'Africa/Cairo', noon)).toBe(false)
    expect(openNow(true, week, [{ from: '2026-12-10', to: '2026-12-20', name: 'Stock-taking' }], 'Africa/Cairo', noon)).toBe(false)
    expect(openNow(true, week, [{ from: '2026-12-15' }], 'Africa/Cairo', noon)).toBe(true)
    // closures are ignored while hours are off
    expect(openNow(false, week, [{ from: '2026-12-14' }], 'Africa/Cairo', noon)).toBe(true)
  })
})

describe('closures', () => {
  it('needs a first day, a last day not before it, and a short name', () => {
    expect(closureErrors([{ from: '2026-12-25' }, { from: '2026-12-25', to: '2026-12-27', name: 'عيد' }])).toEqual([null, null])
    expect(closureErrors([{ from: '' }])).toEqual(['from'])
    expect(closureErrors([{ from: '2026-12-25', to: '2026-12-24' }])).toEqual(['order'])
    expect(closureErrors([{ from: '2026-12-25', name: 'x'.repeat(81) }])).toEqual(['name'])
    expect(closureErrors([{ from: '2026-12-25', to: '' }])).toEqual([null])
  })

  it('sends them first day first, without an empty last day or name', () => {
    expect(cleanClosures([{ from: '2027-01-07', to: '', name: ' ' }, { from: '2026-12-25', to: '2026-12-25', name: ' Christmas ' }, { from: '2026-12-30', to: '2027-01-01' }])).toEqual([
      { from: '2026-12-25', name: 'Christmas' },
      { from: '2026-12-30', to: '2027-01-01', name: null },
      { from: '2027-01-07', name: null },
    ])
    expect(closurePast({ from: '2026-12-01', to: '2026-12-03' }, '2026-12-14')).toBe(true)
    expect(closurePast({ from: '2026-12-14' }, '2026-12-14')).toBe(false)
  })
})

describe('numbers and messages', () => {
  it('reads a whole number in range, in Arabic digits too; empty is "off"', () => {
    expect(wholeNumber('10', 1, 240)).toBe(10)
    expect(wholeNumber(' ١٥ ', 1, 240)).toBe(15)
    expect(wholeNumber('', 1, 240)).toBeNull()
    expect(wholeNumber(null, 1, 240)).toBeNull()
    for (const bad of ['0', '241', '1.5', '-3', 'ten', '1e2']) expect(wholeNumber(bad, 1, 240), bad).toBe('invalid')
  })

  it('keeps a target in minutes and shows whole hours as hours', () => {
    expect(splitMinutes(90)).toEqual({ value: '90', unit: 'minutes' })
    expect(splitMinutes(120)).toEqual({ value: '2', unit: 'hours' })
    expect(splitMinutes(null)).toEqual({ value: '', unit: 'minutes' })
    expect(joinMinutes('2', 'hours')).toBe(120)
    expect(joinMinutes('15', 'minutes')).toBe(15)
    expect(joinMinutes('', 'minutes')).toBeNull()
    expect(joinMinutes('169', 'hours')).toBe('invalid')
    expect(joinMinutes('10081', 'minutes')).toBe('invalid')
    expect(joinMinutes('168', 'hours')).toBe(10080)
  })

  it('an automatic message that is on needs a text in one language, 1,000 characters at most', () => {
    expect(messageError(true, { ar: '', en: ' ' })).toBe('empty')
    expect(messageError(false, { ar: '', en: '' })).toBeNull()
    expect(messageError(true, { ar: 'أهلاً', en: null })).toBeNull()
    expect(messageError(true, { en: 'x'.repeat(1001) })).toBe('long')
  })
})

describe('the team panel', () => {
  it('measures load against capacity (none: no limit)', () => {
    expect(loadOf(3, null)).toEqual({ ratio: null, full: false })
    expect(loadOf(5, 10)).toEqual({ ratio: 0.5, full: false })
    expect(loadOf(12, 10)).toEqual({ ratio: 1, full: true })
  })

  it('lists online first, then away, then offline; the busiest first', () => {
    const list = sortAgents([
      { name: 'c', status: 'offline', open_conversations: 9 },
      { name: 'b', status: 'online', open_conversations: 1 },
      { name: 'a', status: 'away', open_conversations: 4 },
      { name: 'd', status: 'online', open_conversations: 6 },
    ])
    expect(list.map((a) => a.name)).toEqual(['d', 'b', 'a', 'c'])
  })
})

describe('the inbox: team and overdue filters, the due badge', () => {
  const base = { queue: 'open' as const, tag: null, priority: [], unread: false }

  it('sends team and overdue to the list, and reads them back from a saved view', () => {
    expect(viewFilters({ ...base, team: 'none', overdue: true })).toEqual({ status: 'open', team: 'none', overdue: true })
    expect(viewFilters(base)).toEqual({ status: 'open' })
    expect(stateFromFilters({ status: 'open', team: 't1', overdue: true }).state).toMatchObject({ team: 't1', overdue: true })
    expect(stateFromFilters({ status: 'open' }).state).toMatchObject({ team: null, overdue: false })
    expect(narrowingCount({ ...base, team: 't1', overdue: true })).toBe(2)
    expect(narrowingCount(base)).toBe(0)
  })

  it('says overdue, due soon (15 minutes or less), or nothing', () => {
    const now = Date.parse('2026-12-14T10:00:00Z')
    expect(dueState(null, now)).toBeNull()
    expect(dueState({ due_at: null, overdue: false }, now)).toBeNull()
    expect(dueState({ due_at: '2026-12-14T11:00:00Z', overdue: false }, now)).toBeNull()
    expect(dueState({ due_at: '2026-12-14T10:15:00Z', overdue: false }, now)).toEqual({ state: 'soon', minutes: 15 })
    expect(dueState({ due_at: '2026-12-14T10:00:20Z', overdue: false }, now)).toEqual({ state: 'soon', minutes: 1 })
    // our clock reached the due time before the server said so
    expect(dueState({ due_at: '2026-12-14T09:57:00Z', overdue: false }, now)).toEqual({ state: 'overdue', minutes: 3 })
    expect(dueState({ due_at: '2026-12-14T08:00:00Z', overdue: true }, now)).toEqual({ state: 'overdue', minutes: 120 })
    expect(dueState({ overdue: true }, now)).toEqual({ state: 'overdue', minutes: 1 })
  })

  it('says a wait in minutes, hours or days', () => {
    expect(waitParts(0)).toEqual({ n: 1, unit: 'min' })
    expect(waitParts(59)).toEqual({ n: 59, unit: 'min' })
    expect(waitParts(60)).toEqual({ n: 1, unit: 'h' })
    expect(waitParts(150)).toEqual({ n: 2, unit: 'h' })
    expect(waitParts(3000)).toEqual({ n: 2, unit: 'd' })
  })
})

describe('masked phones (#85)', () => {
  it('shows a masked number as the API sent it', () => {
    expect(isMaskedPhone('+2010••••5678')).toBe(true)
    expect(isMaskedPhone('201012345678')).toBe(false)
    expect(isMaskedPhone(null)).toBe(false)
    expect(formatPhone('+2010••••5678')).toBe('+2010••••5678')
    expect(formatPhone('2010••••5678')).toBe('+2010••••5678')
    expect(formatPhone('201012345678')).toBe('+20 10 1234 5678')
  })

  it('never matches a search against a masked number', () => {
    expect(matchesConversation({ contact: { name: 'منى', phone: '+2010••••5678' } }, '5678')).toBe(false)
    expect(matchesConversation({ contact: { name: 'منى', phone: '201012345678' } }, '5678')).toBe(true)
    expect(matchesConversation({ contact: { name: 'منى', phone: '+2010••••5678' } }, 'منى')).toBe(true)
  })
})

describe('response times', () => {
  it('asks for the last N days, 92 at most', () => {
    const now = new Date('2026-12-14T10:00:00Z')
    expect(responsePeriod(7, now)).toEqual({ from: '2026-12-07T10:00:00.000Z', to: '2026-12-14T10:00:00.000Z' })
    expect(Date.parse(responsePeriod(400, now).to) - Date.parse(responsePeriod(400, now).from)).toBe(92 * 86_400_000)
  })

  it('says seconds, minutes and hours in Western digits', () => {
    const units = { h: 'h', min: 'min', s: 's' }
    expect(secondsLabel(null, units)).toBe('—')
    expect(secondsLabel(45, units)).toBe('45 s')
    expect(secondsLabel(780, units)).toBe('13 min')
    expect(secondsLabel(5400, units)).toBe('1 h 30 min')
    expect(secondsLabel(45, { h: 'س', min: 'د', s: 'ث' }, 'ar')).toBe('45 ث')
  })
})

describe('where the screens live', () => {
  it('Team & hours is an inbox setting for people who can see teams', () => {
    const ids = (can: (p: string) => boolean) => settingsNav(can).flatMap((g) => g.items.map((i) => i.id))
    expect(ids((p) => p === 'workspace.teams.view')).toContain('teamHours')
    expect(ids(() => false)).not.toContain('teamHours')
    expect(settingsNav(() => true, () => false).flatMap((g) => g.items.map((i) => i.id))).not.toContain('teamHours')
    expect(settingsSection('/settings/team-hours')).toBe('teamHours')
    expect(settingsSection('/settings/team')).toBe('team')
    expect(helpTopicForPath('/settings/team-hours')).toBe('team-and-hours')
    expect(helpTopicForPath('/settings/team')).toBe('team-and-roles')
  })
})
