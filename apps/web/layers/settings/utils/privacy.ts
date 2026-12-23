/** Settings › Privacy (S27), pure: the retention choices. Tested in tests/unit/privacyPage.spec.ts. */
import type { components } from '~/types/api'

export type Retention = components['schemas']['RetentionSettings']
export const RETENTION_KEYS = ['conversations_days', 'media_days', 'logs_days'] as const
export type RetentionKey = (typeof RETENTION_KEYS)[number]
export type RetentionForm = Record<RetentionKey, string>

export const retentionForm = (r: Retention): RetentionForm => ({ conversations_days: String(r.conversations_days ?? ''), media_days: String(r.media_days ?? ''), logs_days: String(r.logs_days ?? '') })
export const retentionBody = (f: Partial<RetentionForm>) => Object.fromEntries(Object.entries(f).map(([k, v]) => [k, v ? Number(v) : null])) as Partial<Record<RetentionKey, number | null>>

/** The periods offered for a row, within the API's limits, and the saved one when it is another. */
export function retentionChoices(current: string, min = 7, max = 3650): number[] {
  const all = [30, 90, 180, 365, 730, 1095, 1825].filter((d) => d >= min && d <= max)
  return current && !all.includes(Number(current)) ? [...all, Number(current)].sort((a, b) => a - b) : all
}
/** Whether a save erases more than before: a shorter period, or a first one. */
export function erasesMore(before: RetentionForm, after: RetentionForm): boolean {
  return RETENTION_KEYS.some((k) => !!after[k] && (!before[k] || Number(after[k]) < Number(before[k])))
}
