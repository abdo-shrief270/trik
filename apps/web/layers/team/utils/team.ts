/** Pure logic of the live view and of quality, targets and commission (tests/unit/teamReports.spec.ts). */

export interface LiveAgentLike { user_id: string; status: string; on_shift: boolean; awaiting_reply: number; oldest_awaiting_since: string | null; open_conversations: number; effective_capacity: number | null }

/** Longest wait first, then the ones with more waiting, then people who are here. */
export function sortLive<T extends LiveAgentLike>(agents: readonly T[]): T[] {
  const rank: Record<string, number> = { online: 0, away: 1, offline: 2 }
  return [...agents].sort((a, b) => {
    if (a.oldest_awaiting_since !== b.oldest_awaiting_since) {
      if (!a.oldest_awaiting_since) return 1
      if (!b.oldest_awaiting_since) return -1
      return Date.parse(a.oldest_awaiting_since) - Date.parse(b.oldest_awaiting_since)
    }
    return b.awaiting_reply - a.awaiting_reply || (rank[a.status] ?? 3) - (rank[b.status] ?? 3)
  })
}

/** Whole minutes since an instant, never negative (a phone whose clock is behind). */
export const minutesSince = (iso: string | null | undefined, now: number): number | null => (iso && !Number.isNaN(Date.parse(iso)) ? Math.max(0, Math.floor((now - Date.parse(iso)) / 60_000)) : null)

/** How far this computer's clock is behind (or, below zero, ahead of) the server's, from an answer that carries its time. Under a minute is the network, not the clock. */
export function clockOffset(serverTime: string | null | undefined, now: number): number {
  const at = Date.parse(serverTime ?? '')
  return Number.isNaN(at) || Math.abs(at - now) < 60_000 ? 0 : at - now
}

/** How full someone is: amber from 90% of their limit. No limit, no tone. */
export function loadTone(open: number, capacity: number | null): 'indigo' | 'warning' | 'danger' {
  if (!capacity) return 'indigo'
  return open > capacity ? 'danger' : open >= capacity * 0.9 ? 'warning' : 'indigo'
}

/** A quality score as good (85 and up), middling (70 and up) or poor. */
export const scoreTone = (score: number): 'ok' | 'warn' | 'bad' => (score >= 85 ? 'ok' : score >= 70 ? 'warn' : 'bad')

export interface ChecklistItem { key: string; label: string; weight?: number }
export type Answer = boolean | null
/** The score the API will give (weight met ÷ weight answered × 100), for the panel. Null while nothing counts. */
export function reviewScore(items: readonly ChecklistItem[], answers: Readonly<Record<string, Answer | undefined>>): { met: number; of: number; score: number | null; open: number } {
  let met = 0
  let of = 0
  let open = 0
  for (const i of items) {
    const a = answers[i.key]
    if (a === undefined) open++
    if (a === true || a === false) of += i.weight ?? 1
    if (a === true) met += i.weight ?? 1
  }
  return { met, of, score: of ? Math.round((met / of) * 100) : null, open }
}

/** One agent's line of the score table from the per-period averages: the weighted average, the reviews, the trend. */
export function agentScores(rows: readonly { agent_id: string; period: string; reviews: number; average: number }[]): Map<string, { reviews: number; average: number; trend: { period: string; value: number }[] }> {
  const out = new Map<string, { reviews: number; average: number; trend: { period: string; value: number }[] }>()
  for (const r of [...rows].sort((a, b) => a.period.localeCompare(b.period))) {
    const s = out.get(r.agent_id) ?? { reviews: 0, average: 0, trend: [] }
    s.average = (s.average * s.reviews + r.average * r.reviews) / Math.max(1, s.reviews + r.reviews)
    s.reviews += r.reviews
    s.trend.push({ period: r.period, value: r.average })
    out.set(r.agent_id, s)
  }
  return out
}

/** How much of a month is gone (0 to 1) on the workspace's calendar: the mark on the target bars. Today isn't gone yet, so nobody is behind on the first morning. A past month is over, a future one not begun. */
export function monthElapsed(month: string, today: string): { day: number; days: number; share: number } {
  const [y, m] = month.split('-').map(Number)
  const days = new Date(Date.UTC(y!, m!, 0)).getUTCDate()
  const now = today.slice(0, 7)
  const day = month < now ? days : month > now ? 0 : Number(today.slice(8)) - 1
  return { day, days, share: day / days }
}

/** Is a target on pace? Behind by a quarter or more is red, a little behind amber. */
export function paceTone(progress: number | null, elapsed: number): 'success' | 'warning' | 'danger' | 'indigo' {
  if (progress === null || elapsed <= 0) return 'indigo'
  return progress >= elapsed ? 'success' : progress >= elapsed * 0.75 ? 'warning' : 'danger'
}

/** The month `n` months from `month` ("2026-12", -1 → "2026-11"). */
export function shiftMonth(month: string, n: number): string {
  const [y, m] = month.split('-').map(Number)
  return new Date(Date.UTC(y!, m! - 1 + n, 1)).toISOString().slice(0, 7)
}
export const monthRange = (month: string): { from: string; to: string } => ({ from: `${month}-01`, to: new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5)), 0)).toISOString().slice(0, 10) })

/** "1.5" → 150 basis points; null when it is not a percentage between 0 and 100 with at most two decimals. */
export function percentToBp(text: string): number | null {
  const t = text.trim().replace('٫', '.').replace(',', '.')
  if (t === '') return 0
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(t)) return null
  const [whole, part = ''] = t.split('.')
  const bp = Number(whole) * 100 + Number(part.padEnd(2, '0'))
  return bp <= 10_000 ? bp : null
}
export const bpToPercent = (bp: number): string => String(bp / 100)

/** Item keys for a checklist: kept for items that had one, new and unique for the rest. */
export function itemKeys(items: readonly { key?: string }[]): string[] {
  const used = new Set(items.map((i) => i.key).filter(Boolean) as string[])
  let n = 1
  return items.map((i) => {
    if (i.key) return i.key
    while (used.has(`item_${n}`)) n++
    used.add(`item_${n}`)
    return `item_${n}`
  })
}

const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as const
type Hours = Partial<Record<(typeof DAYS)[number], { from: string; to: string }[]>>
/** When today's shift ends ("17:00") for someone who is inside it now, on the workspace's clock; null outside it or with no hours of their own. */
export function shiftUntil(shift: Hours | null | undefined, local: { day: string; time: string }): string | null {
  if (!shift) return null
  const weekday = DAYS[new Date(`${local.day}T00:00:00Z`).getUTCDay()]!
  return shift[weekday]?.find((r) => r.from <= local.time && local.time < r.to)?.to ?? null
}

/** The people waiting for an agent's answer, longest first. */
export function waitingFor<T extends { response?: { awaiting_since?: string | null } | null }>(conversations: readonly T[]): T[] {
  return conversations.filter((c) => !!c.response?.awaiting_since).sort((a, b) => Date.parse(a.response!.awaiting_since!) - Date.parse(b.response!.awaiting_since!))
}
