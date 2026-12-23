/**
 * Pure logic of a settings form (S1 to S33): how many things were changed and not saved yet, and a draft to edit
 * without touching what the API answered. Tested in tests/unit/settingsFrame.spec.ts.
 */

/** Same value? Objects and arrays by content (jsonb answers come back in their own key order). */
export function sameValue(a: unknown, b: unknown): boolean {
  if (a === b) return true
  if (typeof a === 'number' && typeof b === 'number') return Number.isNaN(a) && Number.isNaN(b)
  if (!a || !b || typeof a !== 'object' || typeof b !== 'object') return false
  if (Array.isArray(a) !== Array.isArray(b)) return false
  if (Array.isArray(a) && Array.isArray(b)) return a.length === b.length && a.every((v, i) => sameValue(v, b[i]))
  const ka = Object.keys(a as object).filter((k) => (a as Record<string, unknown>)[k] !== undefined)
  const kb = Object.keys(b as object).filter((k) => (b as Record<string, unknown>)[k] !== undefined)
  return ka.length === kb.length && ka.every((k) => sameValue((a as Record<string, unknown>)[k], (b as Record<string, unknown>)[k]))
}

/** The top-level fields of `draft` that differ from `saved`: the names, in the draft's order. */
export function changedFields<T extends Record<string, unknown>>(saved: T | null | undefined, draft: T | null | undefined): (keyof T & string)[] {
  if (!saved || !draft) return []
  const keys = [...new Set([...Object.keys(draft), ...Object.keys(saved)])]
  return keys.filter((k) => !sameValue(saved[k], draft[k])) as (keyof T & string)[]
}

/** How many fields were changed: the number the save bar names ("2 unsaved changes"). */
export const countChanges = <T extends Record<string, unknown>>(saved: T | null | undefined, draft: T | null | undefined): number => changedFields(saved, draft).length

/** A copy to edit: plain data only (what the API sends), so a change never reaches the saved answer. */
export function cloneDraft<T>(value: T): T {
  return value === undefined ? value : (JSON.parse(JSON.stringify(value)) as T)
}

/** Only the changed fields, for a PATCH that takes "send only the fields to change". */
export function onlyChanges<T extends Record<string, unknown>>(saved: T, draft: T): Partial<T> {
  return Object.fromEntries(changedFields(saved, draft).map((k) => [k, draft[k]])) as Partial<T>
}

/**
 * A newer answer under a draft that is being edited (another tab, a colleague, a poll): what this person changed stays
 * theirs, everything else follows the answer. Without it an old value would count as an edit and be written back.
 */
export function mergeDraft<T extends Record<string, unknown>>(before: T, draft: T, after: T): T {
  const mine = new Set<string>(changedFields(before, draft))
  return Object.fromEntries([...new Set([...Object.keys(after), ...mine])].map((k) => [k, mine.has(k) ? draft[k] : cloneDraft(after[k])])) as T
}

/** A secret shown once, as it stays on screen afterwards: the first and last four, the middle hidden. */
export function maskSecret(value: string): string {
  if (value.length <= 12) return '•'.repeat(Math.max(8, value.length))
  return `${value.slice(0, 4)}${'•'.repeat(8)}${value.slice(-4)}`
}

/** How many settings differ between two request bodies, counting the fields inside each group ("hours.enabled", "messages.away"). */
export function countNested(saved: Record<string, unknown>, draft: Record<string, unknown>): number {
  const flat = (o: Record<string, unknown>) => Object.fromEntries(Object.entries(o).flatMap(([k, v]) => (v && typeof v === 'object' && !Array.isArray(v) ? Object.entries(v).map(([k2, v2]) => [`${k}.${k2}`, v2]) : [[k, v]])))
  return changedFields(flat(saved), flat(draft)).length
}
