/** Pure helpers for live updates (app/composables/useRealtime.ts), kept apart so they can be tested. */
import { getCurrentScope, onScopeDispose } from 'vue'

export type RealtimeEvent =
  | { type: 'conversation.updated'; id: string; status: string; assignee_id: string | null; unread_count: number; last_message_at: string; priority?: string; snoozed_until?: string | null; team_id?: string | null; /** An earlier message came late: it belongs at this time in the thread, not at its end. */ late_message_at?: string }
  // team and hours (#86, #231): someone's status changed; a customer has waited past the response target
  | { type: 'agent.status_changed'; user_id: string; status: 'online' | 'away' | 'offline'; source: 'manual' | 'auto'; at: string; open_count?: number; capacity?: number | null }
  | { type: 'conversation.response_overdue'; id: string; assignee_id: string | null; team_id: string | null; due_at: string }
  // inbox tools (#62, #63, #67, #68): notes, who is looking at a conversation, the tag catalogue
  | { type: 'note.created' | 'note.updated' | 'note.deleted'; id: string; conversation_id: string; author_id: string }
  | { type: 'presence.updated'; conversation_id: string; viewers: { user_id: string; state: 'viewing' | 'typing'; expires_at: string }[] }
  | { type: 'tags.updated' }
  // on the person's own channel: a note mentions them; a conversation they snoozed came back
  | { type: 'mention.created'; workspace_id: string; id: string; note_id: string; conversation_id: string; author_id: string }
  | { type: 'conversation.snooze_ended'; workspace_id: string; conversation_id: string }
  // a follow-up task of this person: its reminder time came
  | { type: 'task.reminder'; workspace_id: string; task_id: string; title: string; due_at: string }
  // notifications (W64), on the person's own channel: something new, or read somewhere else (hints to refetch)
  | { type: 'notification.created'; workspace_id?: string; id?: string; /** This person asked to hear this kind of news. */ sound?: boolean }
  | { type: 'notification.read'; workspace_id?: string }
  | { type: 'order.updated'; id: string; contact_id: string | null; status: string; next_action: string | null }
  | { type: 'confirmation.escalated'; order_id: string; contact_id: string | null; reason: string }
  | { type: 'change_request.updated'; id: string; order_id: string; kind: string; status: string }
  | { type: 'review.unhappy'; order_id: string; contact_id: string | null }
  // the call queue (#193): a call was queued, taken, let go or closed (a hint to refetch)
  | { type: 'call.updated'; id: string; order_id: string; status: string; claimed_by: string | null }
  // a return or exchange moved on (#197): a hint to refetch
  | { type: 'return.updated'; return_id: string; order_id: string; status: string }
  // a failed delivery Trik could not fix in the chat (#196): a person has to
  | { type: 'delivery_rescue.needs_agent'; order_id: string; rescue_id: string; reason: string | null }
  // number health (#54): a quality drop, a restriction, 80% of the messaging limit… (a hint to refetch)
  | { type: 'whatsapp.number_alert'; number_id: string; kind: string }
  // the first message signed by the seller's own Meta app arrived for this number
  | { type: 'whatsapp.number_receiving'; number_id: string }
  // message costs (#133, #136): spend moved after a batch of deliveries (no amounts: refetch the meter); a budget level was crossed
  | { type: 'message_costs.changed' }
  | { type: 'message_costs.budget_alert'; scope?: string; level?: number }
  | { type: 'badges.updated'; workspace_id: string; unread: number; assigned_to_me: number }
  | { type: 'resync' }

const EVENT_TYPES = new Set([
  'conversation.updated', 'order.updated', 'confirmation.escalated', 'badges.updated', 'change_request.updated', 'review.unhappy',
  'note.created', 'note.updated', 'note.deleted', 'presence.updated', 'tags.updated', 'mention.created', 'conversation.snooze_ended', 'task.reminder',
  'agent.status_changed', 'conversation.response_overdue', 'whatsapp.number_alert', 'whatsapp.number_receiving', 'message_costs.changed', 'message_costs.budget_alert',
  'call.updated', 'return.updated', 'delivery_rescue.needs_agent', 'notification.created', 'notification.read',
])

/** Recognises our messages; anything else is ignored (never trust a payload's shape blindly). */
export function asEvent(data: unknown): RealtimeEvent | null {
  if (!data || typeof data !== 'object') return null
  const t = (data as { type?: unknown }).type
  if (typeof t !== 'string' || !EVENT_TYPES.has(t)) return null
  // the one event whose payload is used as data (the others are hints to refetch): check its shape
  if (t === 'presence.updated' && !Array.isArray((data as { viewers?: unknown }).viewers)) return null
  // a status is shown as it arrives: only one of the three we know
  if (t === 'agent.status_changed' && !['online', 'away', 'offline'].includes((data as { status?: unknown }).status as string)) return null
  return data as RealtimeEvent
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
