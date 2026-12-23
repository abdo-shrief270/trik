import { describe, expect, it } from 'vitest'
import { besideStage, closeDay, closeIsLate, daysInStage, hasOpenStage, movedTotals, nameProblems, openTotals, type Stage } from '../../layers/crm/utils/deals'
import { dealTasks, fromWall, groupTasks, taskGroup, taskPatch, tomorrowAtTen, toWall, whenQuery, type Task } from '../../layers/crm/utils/tasks'

const CAIRO = 'Africa/Cairo'
const NOW = new Date('2026-12-23T12:00:00Z') // 14:00 in Cairo
const stage = (id: string, kind: Stage['kind'], deals = 0, value = 0): Stage => ({ id, key: null, name: id, kind, position: 0, deals, value })
const task = (id: string, due: string, over: Partial<Task> = {}): Task => ({
  id, title: id, notes: null, status: 'open', due_at: due, overdue: false, remind_at: due, reminded_at: null, owner_id: 'me', contact: null, conversation_id: null, deal_id: null,
  completed_at: null, completed_by: null, created_by: null, created_at: due, updated_at: due, ...over,
})

describe('the pipeline', () => {
  const stages = [stage('new', 'open', 2, 300), stage('talking', 'open', 1, 100), stage('won', 'won', 9, 900), stage('lost', 'lost')]
  it('adds up only the open stages', () => expect(openTotals(stages)).toEqual({ count: 3, value: 400 }))
  it('finds the stages beside one', () => {
    expect(besideStage(stages, 'new')).toMatchObject({ before: null, after: { id: 'talking' } })
    expect(besideStage(stages, 'lost')).toMatchObject({ before: { id: 'won' }, after: null })
    expect(besideStage(stages, 'gone')).toEqual({ before: null, after: null })
  })
  it('moves a deal between the totals', () => {
    const next = movedTotals(stages, { value: 100, stage_id: 'talking' }, 'won')
    expect(next.map((s) => [s.deals, s.value])).toEqual([[2, 300], [0, 0], [10, 1000], [0, 0]])
    expect(movedTotals(stages, { value: 100, stage_id: 'new' }, 'new')).toEqual(stages)
  })
  it('knows how long and how late', () => {
    expect(daysInStage({ stage_entered_at: '2026-12-20T11:00:00Z' }, NOW.getTime())).toBe(3)
    expect(daysInStage({ stage_entered_at: 'nonsense' }, NOW.getTime())).toBe(0)
    expect(closeIsLate({ status: 'open', expected_close_on: '2026-12-22' }, '2026-12-23')).toBe(true)
    expect(closeIsLate({ status: 'open', expected_close_on: '2026-12-23' }, '2026-12-23')).toBe(false)
    expect(closeIsLate({ status: 'won', expected_close_on: '2026-12-01' }, '2026-12-23')).toBe(false)
  })
  it('says the year of a closing day only when it is another one', () => {
    expect(closeDay('2026-12-30', 'en', '2026-12-23')).not.toContain('2026')
    expect(closeDay('2027-01-02', 'en', '2026-12-23')).toContain('2027')
    expect(closeDay('2027-01-02', 'ar', '2026-12-23')).toContain('يناير') // never 2027/01/02
  })
  it('checks the names of stages and reasons', () => {
    expect(nameProblems([{ key: 'a', text: ' New ' }, { key: 'b', text: 'new' }, { key: 'c', text: ' ' }, { key: 'd', text: 'x'.repeat(61) }], 60)).toEqual({ b: 'repeated', c: 'required', d: 'tooLong' })
    expect(hasOpenStage([{ kind: 'won' }, { kind: 'lost' }])).toBe(false)
  })
})

describe('follow-up tasks', () => {
  it('groups by the days of the workspace, not of UTC', () => {
    expect(taskGroup('2026-12-23T11:59:00Z', NOW, CAIRO)).toBe('overdue')
    expect(taskGroup('2026-12-23T21:59:00Z', NOW, CAIRO)).toBe('today') // 23:59 in Cairo
    expect(taskGroup('2026-12-23T22:01:00Z', NOW, CAIRO)).toBe('week') // 00:01 tomorrow in Cairo
    expect(taskGroup('2026-12-30T21:59:00Z', NOW, CAIRO)).toBe('week')
    expect(taskGroup('2026-12-30T22:01:00Z', NOW, CAIRO)).toBe('later')
  })
  it('lists only the groups that hold something, the oldest due first', () => {
    const groups = groupTasks([task('b', '2026-12-24T10:00:00Z'), task('a', '2026-12-20T10:00:00Z'), task('c', '2026-12-19T10:00:00Z')], NOW, CAIRO)
    expect(groups.map((g) => [g.id, g.tasks.map((x) => x.id)])).toEqual([['overdue', ['c', 'a']], ['week', ['b']]])
  })
  it('asks the API for the same ranges', () => {
    expect(whenQuery(null, NOW, CAIRO)).toEqual({})
    expect(whenQuery('overdue', NOW, CAIRO)).toEqual({ overdue: '1' })
    expect(whenQuery('today', NOW, CAIRO)).toEqual({ due_from: NOW.toISOString(), due_to: '2026-12-23T21:59:59.999Z' })
    expect(whenQuery('week', NOW, CAIRO)).toEqual({ due_from: '2026-12-23T22:00:00.000Z', due_to: '2026-12-30T21:59:59.999Z' })
  })
  it('reads and writes the workspace clock, across a clock change', () => {
    expect(toWall('2026-12-23T12:00:00Z', CAIRO)).toBe('2026-12-23T14:00')
    expect(fromWall('2026-12-23T14:00', CAIRO)).toBe('2026-12-23T12:00:00.000Z')
    // summer time in Egypt: three hours ahead
    expect(fromWall('2026-07-01T10:00', CAIRO)).toBe('2026-07-01T07:00:00.000Z')
    for (const wall of ['2026-04-24T03:30', '2026-10-30T10:00', '2026-10-29T22:00']) expect(toWall(fromWall(wall, CAIRO), CAIRO)).toBe(wall)
    expect(fromWall('', CAIRO)).toBeNull()
    expect(toWall(null, CAIRO)).toBe('')
    expect(tomorrowAtTen(new Date('2026-12-23T22:30:00Z'), CAIRO)).toBe('2026-12-25T10:00') // already the 24th in Cairo
  })
  it('sends what an edit changed, and the reminder the form shows', () => {
    const DUE = '2026-12-24T08:00:00Z'
    const form = (x: Task, over = {}) => ({ title: x.title, notes: x.notes ?? '', due: toWall(x.due_at, CAIRO), remind: toWall(x.remind_at, CAIRO), owner: x.owner_id, ...over })
    const x = task('a', DUE)
    expect(taskPatch(x, form(x), CAIRO)).toEqual({})
    expect(taskPatch(x, form(x, { title: ' Call ', owner: 'sara' }), CAIRO)).toEqual({ title: 'Call', owner_id: 'sara' })
    // a reminder at the due time moves with it (the API does that)
    expect(taskPatch(x, form(x, { due: '2026-12-25T10:00' }), CAIRO)).toEqual({ due_at: '2026-12-25T08:00:00.000Z' })
    // one an hour before, or none, would be moved to the new due time unless it is sent
    const early = task('a', DUE, { remind_at: '2026-12-24T07:00:00Z' })
    expect(taskPatch(early, form(early, { due: '2026-12-25T10:00' }), CAIRO)).toEqual({ due_at: '2026-12-25T08:00:00.000Z', remind_at: '2026-12-24T07:00:00.000Z' })
    const none = task('a', DUE, { remind_at: null })
    expect(taskPatch(none, form(none, { due: '2026-12-25T10:00' }), CAIRO)).toEqual({ due_at: '2026-12-25T08:00:00.000Z', remind_at: null })
  })
  it('marks a deal with its most urgent task', () => {
    const due = dealTasks([task('1', '2026-12-23T15:00:00Z', { deal_id: 'a' }), task('2', '2026-12-22T15:00:00Z', { deal_id: 'a' }), task('3', '2026-12-23T16:00:00Z', { deal_id: 'b' }), task('4', '2026-12-28T16:00:00Z', { deal_id: 'c' }), task('5', '2026-12-01T16:00:00Z', { deal_id: 'd', status: 'done' })], NOW, CAIRO)
    expect([...due]).toEqual([['a', 'overdue'], ['b', 'today']])
  })
})
