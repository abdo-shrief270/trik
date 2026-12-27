/**
 * What a reply costs right now (#135), for the small marker beside the composer. Pure: the composer passes the
 * conversation's messaging window and the clock. Tested in tests/unit/reports.spec.ts.
 */
export interface WindowLike {
  open?: boolean
  closes_at?: string | null
  free_until?: string | null
  free_reply?: boolean
  free_reason?: 'entry_point' | 'free_tier' | null
}

export type FreeReplyState =
  /** The 24-hour window is closed: only a template can be sent (and templates are paid by category). */
  | { kind: 'template' }
  /** A reply costs nothing for this long: a free entry point (Meta's days after an ad, up to 7), or the number's free monthly messages. */
  | { kind: 'free'; reason: 'entry_point' | 'free_tier'; hours: number; minutes: number }
  /** The window is open but the number's free messages for the month are used up: a reply is billed as a service message. */
  | { kind: 'paid' }

const parse = (iso: string | null | undefined): number => (iso ? Date.parse(iso) : Number.NaN)

/**
 * The state at `now` (milliseconds). The countdown is to the first thing that ends the free reply: the 24-hour
 * window closing, or (for an entry point) its free days running out. `closes_at` and `free_until` are instants,
 * so the browser's time zone never changes the answer. Null: nothing to say (no window data).
 */
export function freeReplyState(window: WindowLike | null | undefined, now: number): FreeReplyState | null {
  if (!window) return null
  const closes = parse(window.closes_at)
  const open = !!window.open && (Number.isNaN(closes) || closes > now)
  if (!open) return { kind: 'template' }
  const freeUntil = parse(window.free_until)
  const entry = !Number.isNaN(freeUntil) && freeUntil > now
  // The entry point outlives what the API said when the list was loaded; the free tier is only known from the API.
  const reason = entry ? 'entry_point' : window.free_reply && window.free_reason === 'free_tier' ? 'free_tier' : null
  if (!reason) return window.free_reply === false ? { kind: 'paid' } : null
  const ends = [closes, reason === 'entry_point' ? freeUntil : Number.NaN].filter((n) => !Number.isNaN(n))
  const ms = ends.length ? Math.min(...ends) - now : 0
  const total = Math.max(0, Math.floor(ms / 60_000))
  return { kind: 'free', reason, hours: Math.floor(total / 60), minutes: total % 60 }
}
