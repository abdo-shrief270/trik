/** Follow-up tasks (W15; #272): the groups by due time and the wall-clock fields. Pure, tested in tests/unit/tasks.spec.ts. */
import type { components } from '~/types/api'
import { dayBounds, todayIn, zoneOffsetMinutes } from '../../ui/utils/format'
import { addDays } from '../../ui/utils/daterange'

export type Task = components['schemas']['CrmTask']
export type TaskGroupId = 'overdue' | 'today' | 'week' | 'later'
export const TASK_GROUPS: readonly TaskGroupId[] = ['overdue', 'today', 'week', 'later']

/** Which group an open task is in: past due, later today, in the next seven days, or after. Days are the workspace's. */
export function taskGroup(due: string, now: Date, timeZone: string): TaskGroupId {
  const at = Date.parse(due)
  if (at < now.getTime()) return 'overdue'
  const today = todayIn(timeZone, now)
  const end = (day: string) => Date.parse(dayBounds(day, timeZone)!.to)
  return at <= end(today) ? 'today' : at <= end(addDays(today, 7)) ? 'week' : 'later'
}
/** The open tasks as the page lists them: only the groups that hold something, each oldest due first. */
export function groupTasks(tasks: readonly Task[], now: Date, timeZone: string): { id: TaskGroupId; tasks: Task[] }[] {
  const groups = new Map<TaskGroupId, Task[]>()
  for (const task of [...tasks].sort((a, b) => Date.parse(a.due_at) - Date.parse(b.due_at))) {
    const g = taskGroup(task.due_at, now, timeZone)
    groups.set(g, [...(groups.get(g) ?? []), task])
  }
  return TASK_GROUPS.flatMap((id) => (groups.has(id) ? [{ id, tasks: groups.get(id)! }] : []))
}

export type TaskWhen = 'overdue' | 'today' | 'week'
/** The API's filter for a "When" choice. */
export function whenQuery(when: TaskWhen | null, now: Date, timeZone: string): { overdue?: '1'; due_from?: string; due_to?: string } {
  if (!when) return {}
  if (when === 'overdue') return { overdue: '1' }
  const today = todayIn(timeZone, now)
  if (when === 'today') return { due_from: now.toISOString(), due_to: dayBounds(today, timeZone)!.to }
  return { due_from: dayBounds(addDays(today, 1), timeZone)!.from, due_to: dayBounds(addDays(today, 7), timeZone)!.to }
}

/** An instant as a `datetime-local` value on the workspace's clock. */
export function toWall(iso: string | null | undefined, timeZone: string): string {
  const at = iso ? new Date(iso) : null
  return !at || Number.isNaN(at.getTime()) ? '' : new Date(at.getTime() + zoneOffsetMinutes(at, timeZone) * 60_000).toISOString().slice(0, 16)
}
/** A `datetime-local` value, read on the workspace's clock (never the browser's), as an instant; null when it is not one. */
export function fromWall(value: string, timeZone: string): string | null {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(value)) return null
  const wall = Date.parse(`${value.slice(0, 16)}:00Z`)
  if (Number.isNaN(wall)) return null
  // the offset at the instant itself: the first guess can sit on the other side of a clock change
  const guess = wall - zoneOffsetMinutes(new Date(wall), timeZone) * 60_000
  return new Date(wall - zoneOffsetMinutes(new Date(guess), timeZone) * 60_000).toISOString()
}
export interface TaskForm { title: string; notes: string; due: string; remind: string; owner: string }
/**
 * What an edit changed. The API moves the reminder along with a new due time unless it is sent: a reminder set apart
 * from the due time, or taken off, is sent with it, so what the form shows is what is kept.
 */
export function taskPatch(x: Pick<Task, 'title' | 'notes' | 'due_at' | 'remind_at' | 'owner_id'>, f: TaskForm, timeZone: string): { title?: string; notes?: string | null; due_at?: string; remind_at?: string | null; owner_id?: string } {
  const title = f.title.trim()
  const notes = f.notes.trim() || null
  const due = f.due !== toWall(x.due_at, timeZone) ? fromWall(f.due, timeZone) : null
  const remindChanged = f.remind !== toWall(x.remind_at, timeZone)
  const apart = due !== null && toWall(x.remind_at, timeZone) !== toWall(x.due_at, timeZone)
  return {
    ...(title !== x.title ? { title } : {}),
    ...(notes !== (x.notes ?? null) ? { notes } : {}),
    ...(due ? { due_at: due } : {}),
    ...(remindChanged || apart ? { remind_at: f.remind ? fromWall(f.remind, timeZone) : null } : {}),
    ...(f.owner !== x.owner_id ? { owner_id: f.owner } : {}),
  }
}

/** Tomorrow at ten: when a follow-up is due unless someone says otherwise. */
export const tomorrowAtTen = (now: Date, timeZone: string): string => `${addDays(todayIn(timeZone, now), 1)}T10:00`

/** The most urgent open task per deal, for the chip on its card. */
export function dealTasks(tasks: readonly Task[], now: Date, timeZone: string): Map<string, 'overdue' | 'today'> {
  const out = new Map<string, 'overdue' | 'today'>()
  for (const task of tasks) {
    if (!task.deal_id || task.status !== 'open') continue
    const g = taskGroup(task.due_at, now, timeZone)
    if (g === 'overdue' || (g === 'today' && !out.has(task.deal_id))) out.set(task.deal_id, g)
  }
  return out
}
