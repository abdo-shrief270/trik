import type { components } from '~/types/api'
import { toWesternDigits } from '../../layers/ui/utils/format'
import type { HelpTopic } from './help'

/** Trik support, as the seller sees it (A9, A10). Pure parts, tested in tests/unit/support.spec.ts. */
export type Ticket = components['schemas']['SupportTicket']
export type TicketDetail = components['schemas']['SupportTicketDetail']
export type TicketStatus = Ticket['status']

export const TICKET_VIEWS = ['all', 'waiting', 'open', 'done'] as const
export type TicketView = (typeof TICKET_VIEWS)[number]
export const isTicketView = (v: unknown): v is TicketView => typeof v === 'string' && (TICKET_VIEWS as readonly string[]).includes(v)

/** GET /support/tickets answers the newest 50 and no more: at that many, the page says "your latest 50". */
export const TICKETS_MAX = 50

const VIEW_OF: Record<TicketStatus, Exclude<TicketView, 'all'>> = { new: 'open', open: 'open', waiting: 'waiting', solved: 'done', closed: 'done' }
export const TICKET_TONE: Record<TicketStatus, 'info' | 'warn' | 'ok' | 'mute'> = { new: 'info', open: 'info', waiting: 'warn', solved: 'ok', closed: 'mute' }

export function ticketCounts(tickets: readonly Pick<Ticket, 'status'>[]): Record<TicketView, number> {
  const n = { all: tickets.length, waiting: 0, open: 0, done: 0 }
  for (const tk of tickets) n[VIEW_OF[tk.status]]++
  return n
}

/** The rows of a view that hold every typed word, in the subject or as the number ("#2291", "٢٢٩١"). */
export function filterTickets<T extends Pick<Ticket, 'status' | 'subject' | 'number'>>(tickets: readonly T[], view: TicketView, search: string): T[] {
  const words = toWesternDigits(search).toLocaleLowerCase().split(/\s+/).filter(Boolean)
  return tickets.filter((tk) => {
    if (view !== 'all' && VIEW_OF[tk.status] !== view) return false
    const text = `#${tk.number} ${tk.subject.toLocaleLowerCase()}`
    return words.every((w) => text.includes(w))
  })
}

/** From the conversation: when support first answered (minutes after it was opened) and who answered last. */
export function ticketFacts(ticket: Pick<TicketDetail, 'created_at' | 'events'>): { firstAnswerMinutes: number | null; answeredBy: string | null } {
  const staff = ticket.events.filter((e) => e.author_type === 'staff' && e.kind === 'message')
  const first = staff[0]
  return {
    firstAnswerMinutes: first ? Math.max(0, Math.round((Date.parse(first.at) - Date.parse(ticket.created_at)) / 60_000)) : null,
    answeredBy: [...staff].reverse().find((e) => e.author)?.author ?? null,
  }
}

/**
 * The access request a staff message carries: the link HQ gives them (`…/settings/team?workspace=…&support_request=…`).
 * It opens under Settings, Privacy now, and the older address leads there: both count. `url` is the link as written: the card replaces it in the message. Only a link to this very app counts, so a message cannot dress another address up as one.
 */
export function accessRequestIn(body: string | null | undefined, origin: string): { workspace: string; token: string; url: string } | null {
  for (const text of (body ?? '').match(/https?:\/\/[^\s<>"']+/g) ?? []) {
    try {
      const url = new URL(text)
      if (url.origin !== origin || !['/settings/team', '/settings/privacy'].includes(url.pathname)) continue
      const workspace = url.searchParams.get('workspace') ?? ''
      const token = /^[A-Za-z0-9]{48}/.exec(url.searchParams.get('support_request') ?? '')?.[0] ?? ''
      if (token && /^[0-9a-f-]{36}$/i.test(workspace)) return { workspace, token, url: text }
    } catch { /* not an address */ }
  }
  return null
}

/** The guides that answer what sellers ask most (the "Faster answers" card). */
export const FASTER_ANSWERS: readonly { id: 'message' | 'template' | 'number'; topic: HelpTopic }[] = [
  { id: 'message', topic: 'message-window' },
  { id: 'template', topic: 'template-status' },
  { id: 'number', topic: 'connect-whatsapp' },
]
