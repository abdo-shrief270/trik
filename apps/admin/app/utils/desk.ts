/** The help desk's tones: one place for the queue, a ticket and a workspace's tickets. */
export const deskPriorityTone = { urgent: 'danger', high: 'warning', normal: 'neutral', low: 'neutral' } as const
export const deskStatusTone = { new: 'danger', open: 'info', waiting: 'warning', solved: 'success', closed: 'neutral' } as const

/** Seconds as the first reply reads: minutes under two hours, then hours, then days. */
export function replyTime(seconds: number | null | undefined): { unit: 'min' | 'hour' | 'day'; n: number } | null {
  if (seconds === null || seconds === undefined || seconds < 0) return null
  if (seconds < 7200) return { unit: 'min', n: Math.max(1, Math.round(seconds / 60)) }
  if (seconds < 172_800) return { unit: 'hour', n: Math.round(seconds / 3600) }
  return { unit: 'day', n: Math.round(seconds / 86_400) }
}
