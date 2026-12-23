/** The deals pipeline (W14; #270, #271): what the board and the list decide without the network. Tested in tests/unit/deals.spec.ts. */
import type { components } from '~/types/api'
import { calendarDayLabel } from '../../ui/utils/daterange'
import { intlLocale } from '../../ui/utils/format'

export type Deal = components['schemas']['Deal']
export type Stage = components['schemas']['PipelineStage']
export type StageKind = Stage['kind']

export const openTotals = (stages: readonly Stage[]): { count: number; value: number } =>
  stages.filter((s) => s.kind === 'open').reduce((sum, s) => ({ count: sum.count + s.deals, value: sum.value + s.value }), { count: 0, value: 0 })

export const STAGE_DOT: Record<StageKind, string> = { open: 'bg-indigo', won: 'bg-success', lost: 'bg-line-strong' }

/** The stage before and after one, for the buttons of a phone (null at the ends). */
export function besideStage(stages: readonly Stage[], id: string): { before: Stage | null; after: Stage | null } {
  const i = stages.findIndex((s) => s.id === id)
  return i < 0 ? { before: null, after: null } : { before: stages[i - 1] ?? null, after: stages[i + 1] ?? null }
}

/** The stages' totals after a deal moved, so the headings follow at once (the API's answer replaces them). */
export function movedTotals(stages: readonly Stage[], deal: Pick<Deal, 'value' | 'stage_id'>, to: string): Stage[] {
  if (deal.stage_id === to) return [...stages]
  return stages.map((s) => {
    if (s.id === deal.stage_id) return { ...s, deals: Math.max(0, s.deals - 1), value: Math.max(0, s.value - deal.value) }
    return s.id === to ? { ...s, deals: s.deals + 1, value: s.value + deal.value } : s
  })
}

const DAY = 86_400_000
/** Whole days since the deal entered its stage. */
export function daysInStage(deal: Pick<Deal, 'stage_entered_at'>, now: number = Date.now()): number {
  const at = Date.parse(deal.stage_entered_at)
  return Number.isNaN(at) ? 0 : Math.max(0, Math.floor((now - at) / DAY))
}
/** Is an open deal past the day it should have closed (`today` in the workspace's zone, YYYY-MM-DD)? */
export const closeIsLate = (deal: Pick<Deal, 'status' | 'expected_close_on'>, today: string): boolean => deal.status === 'open' && !!deal.expected_close_on && deal.expected_close_on < today

/** The day a deal should close, for a card or a row: the year only when it is not this one (`today`: YYYY-MM-DD). */
export const closeDay = (day: string, locale: string, today: string): string => (day.slice(0, 4) === today.slice(0, 4)
  ? calendarDayLabel(day, locale, 'short')
  : new Intl.DateTimeFormat(intlLocale(locale), { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`)))

// ---- pipeline settings ----------------------------------------------------------------------------------------------------

export interface StageRow { key: string; id: string | null; name: string; kind: StageKind; deals: number }
export interface ReasonRow { key: string; id: string | null; label: string }
export const STAGES_MAX = 20
export const REASONS_MAX = 50

export type PipelineProblem = 'required' | 'tooLong' | 'repeated'
/** What is wrong with each name, by row key. */
export function nameProblems(rows: readonly { key: string; text: string }[], max: number): Record<string, PipelineProblem> {
  const out: Record<string, PipelineProblem> = {}
  const seen = new Set<string>()
  for (const row of rows) {
    const text = row.text.trim()
    const fold = text.toLowerCase()
    if (!text) out[row.key] = 'required'
    else if ([...text].length > max) out[row.key] = 'tooLong'
    else if (seen.has(fold)) out[row.key] = 'repeated'
    seen.add(fold)
  }
  return out
}
/** At least one stage must stay open: a new deal starts there. */
export const hasOpenStage = (rows: readonly Pick<StageRow, 'kind'>[]): boolean => rows.some((r) => r.kind === 'open')
