/**
 * What the command bar found (M5): GET /search's customers, orders and conversations as its rows. A section is null when
 * this person may not see it, so nothing of it is listed. Pure; tested in tests/unit/search.spec.ts.
 */
import type { components } from '~/types/api'
import type { ChipTone } from '../../layers/ui/utils/kit'
import { isNumberQuery, type CommandItem, type CommandQuery } from '../../layers/ui/utils/command'

export type SearchResult = components['schemas']['CommandSearchResult']

export interface SearchWords {
  groups: { customers: string; orders: string; conversations: string }
  noName: string
  number: (n: string) => string
  phone: (digits: string) => string
  money: (m: { amount: number; currency: string }) => string
  status: (status: string) => { tone: ChipTone; label: string }
  when: (iso: string) => string
  unread: (n: number) => string
  closed: string
}

/** Left-to-right text (a phone, an order number) and a name, each kept whole inside a line of either direction. */
const ltr = (text: string) => `\u2066${text}\u2069`
const own = (text: string) => `\u2068${text}\u2069`

/** The API's shortest search. One character asks for nothing. */
export const searchText = (q: CommandQuery): string | null => {
  const text = [...q.text.trim()].slice(0, 100).join('')
  return q.mode !== 'actions' && [...text].length >= 2 ? text : null
}

/** `#` lists orders only, `@` people only; digits put the orders first, words the customers (the first row is the one under Enter). */
export function searchItems(found: SearchResult, query: CommandQuery, w: SearchWords): CommandItem[] {
  const customers: CommandItem[] = (found.customers ?? []).map((c) => ({
    id: `customer:${c.id}`, kind: 'result', group: w.groups.customers, scope: 'people', icon: 'user',
    label: c.name?.trim() || ltr(w.phone(c.phone)), hint: c.name?.trim() ? ltr(w.phone(c.phone)) : undefined, to: `/contacts/${c.id}`,
  }))
  const orders: CommandItem[] = (found.orders ?? []).map((o) => ({
    id: `order:${o.id}`, kind: 'result', group: w.groups.orders, scope: 'orders', icon: 'orders',
    label: `${ltr(`#${w.number(o.number)}`)} · ${own(w.money({ amount: o.total, currency: o.currency }))}`,
    hint: [o.customer_name?.trim() ? own(o.customer_name.trim()) : '', o.placed_at ? own(w.when(o.placed_at)) : ''].filter(Boolean).join(' · ') || undefined,
    chip: w.status(o.status), to: `/orders/${o.id}`,
  }))
  const chats: CommandItem[] = (found.conversations ?? []).map((c) => ({
    id: `conversation:${c.id}`, kind: 'result', group: w.groups.conversations, scope: 'people', icon: 'chat',
    label: c.contact_name?.trim() || w.noName, hint: own(w.when(c.last_message_at)),
    chip: c.unread_count ? { tone: 'info', label: w.unread(c.unread_count) } : c.status === 'closed' ? { tone: 'mute', label: w.closed } : undefined,
    to: { path: '/inbox', query: { c: c.id } },
  }))
  if (query.mode === 'orders') return orders
  if (query.mode === 'people') return [...customers, ...chats]
  return isNumberQuery(query.text) ? [...orders, ...customers, ...chats] : [...customers, ...orders, ...chats]
}
