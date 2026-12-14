/** Pure helpers for live updates (app/composables/useRealtime.ts), kept apart so they can be tested. */
import { getCurrentScope, onScopeDispose } from 'vue'

export type RealtimeEvent =
  | { type: 'conversation.updated'; id: string; status: string; assignee_id: string | null; unread_count: number; last_message_at: string }
  | { type: 'order.updated'; id: string; contact_id: string | null; status: string; next_action: string | null }
  | { type: 'confirmation.escalated'; order_id: string; contact_id: string | null; reason: string }
  | { type: 'change_request.updated'; id: string; order_id: string; kind: string; status: string }
  | { type: 'review.unhappy'; order_id: string; contact_id: string | null }
  | { type: 'badges.updated'; workspace_id: string; unread: number; assigned_to_me: number }
  | { type: 'resync' }

/** Recognises our messages; anything else is ignored (never trust a payload's shape blindly). */
export function asEvent(data: unknown): RealtimeEvent | null {
  if (!data || typeof data !== 'object') return null
  const t = (data as { type?: unknown }).type
  return t === 'conversation.updated' || t === 'order.updated' || t === 'confirmation.escalated' || t === 'badges.updated' || t === 'change_request.updated' || t === 'review.unhappy'
    ? (data as RealtimeEvent)
    : null
}

/** Runs `fn` once, `ms` after the last call (a burst of updates becomes one refetch). */
export function settle(fn: () => unknown, ms = 400): () => void {
  let t: ReturnType<typeof setTimeout> | undefined
  if (getCurrentScope()) onScopeDispose(() => clearTimeout(t))
  return () => {
    clearTimeout(t)
    t = setTimeout(fn, ms)
  }
}
