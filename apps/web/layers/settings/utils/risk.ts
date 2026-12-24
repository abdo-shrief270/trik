/**
 * Refusal risk settings (S15), pure: which rules there are, and an order's score with the points being edited. Tested
 * in tests/unit/riskSettings.spec.ts. The rules are the API's (`RiskScorer`, rules-v1): an order's reasons already say
 * which rules it met and for how many points, so a new weight only changes how much each one counts.
 */
export const RISK_RULES = ['baseline', 'first_order', 'refused_before', 'cancelled_before', 'unreachable_before', 'delivered_before', 'high_value', 'address_incomplete', 'address_flagged', 'late_night'] as const
export type RiskRule = (typeof RISK_RULES)[number]
export type RiskWeights = Record<RiskRule, number>
export const isRiskRule = (v: string): v is RiskRule => (RISK_RULES as readonly string[]).includes(v)

export const riskWeights = (w: Partial<Record<string, number>> | null | undefined): RiskWeights => Object.fromEntries(RISK_RULES.map((r) => [r, w?.[r] ?? 0])) as RiskWeights

export const weightOk = (v: unknown): boolean => typeof v === 'number' && Number.isInteger(v) && v >= -50 && v <= 50
export const thresholdOk = (v: unknown): boolean => typeof v === 'number' && Number.isInteger(v) && v >= 1 && v <= 100

export interface RiskReasonLike { code: string; points: number }

/** Rules that may count partly: half a large order's points at 1.5×, a third for an address that is nearly right. */
const PART: Partial<Record<RiskRule, number>> = { high_value: 2, address_incomplete: 3 }

/** Points of one met rule with another weight. */
export function repoint(rule: RiskRule, points: number, saved: number, next: number): number {
  if (!saved) return 0 // the rule counted for nothing: the order doesn't say whether it was met
  const part = PART[rule]
  if (part) return points === saved ? next : Math.trunc(next / part)
  return Math.round(points / saved) * next
}

/** The order's score and reasons with the points being edited. `unknown`: rules that were at 0, so this order can't tell. */
export function rescore<R extends RiskReasonLike>(reasons: readonly R[], saved: RiskWeights, next: RiskWeights): { score: number; reasons: R[]; unknown: RiskRule[] } {
  const met = reasons.flatMap((r) => (isRiskRule(r.code) ? [{ ...r, points: repoint(r.code, r.points, saved[r.code], next[r.code]) }] : []))
  // the starting point is on every order, also when it counted for nothing
  if (!met.some((r) => r.code === 'baseline') && next.baseline) met.unshift({ code: 'baseline', points: next.baseline } as unknown as R)
  const out = met.filter((r) => r.points !== 0)
  let sum = out.reduce((n, r) => n + r.points, 0)
  const prepaid = reasons.find((r) => r.code === 'prepaid')
  if (prepaid && sum > 0) {
    const off = -Math.round(sum * 0.7)
    out.push({ ...prepaid, points: off })
    sum += off
  }
  return {
    score: Math.max(0, Math.min(100, sum)),
    reasons: out.sort((a, b) => Math.abs(b.points) - Math.abs(a.points)),
    unknown: RISK_RULES.filter((r) => r !== 'baseline' && !saved[r] && next[r]),
  }
}
export const signed = (n: number): string => `${n > 0 ? '+' : n < 0 ? '−' : ''}${Math.abs(n)}`
