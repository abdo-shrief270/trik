/**
 * Pure helpers for the notifications panel (W64, X5): the tabs and their counts, what each event says and where it
 * leads, the days it is grouped under, and the list arithmetic of a feed that is read, extended and refreshed.
 * Tested in tests/unit/notifications.spec.ts.
 */
import type { components } from '../../../app/types/api'
import { formatTime, intlLocale, todayIn } from '../../ui/utils/format'
import type { IconName } from '../../ui/utils/icons'
import { isCallReason } from '../../confirmations/utils/board'

export type ApiNotification = components['schemas']['Notification']
export type NotificationUnread = components['schemas']['NotificationUnread']
type Mention = components['schemas']['InboxMention']

export type NotifyKind = ApiNotification['kind']
export type NotifyTab = 'all' | NotifyKind
export const NOTIFY_KINDS: readonly NotifyKind[] = ['mention', 'assignment', 'order', 'system']
/** The drawn order: All, Mentions, Assigned, Orders, System. */
export const NOTIFY_TABS: readonly NotifyTab[] = ['all', ...NOTIFY_KINDS]
export const isNotifyKind = (v: unknown): v is NotifyKind => typeof v === 'string' && (NOTIFY_KINDS as readonly string[]).includes(v)

/**
 * How long the API keeps a notification (`NOTIFICATIONS_KEEP_DAYS`, pruned daily). The API does not send the number:
 * change it here if the server's setting changes.
 */
export const NOTIFY_KEEP_DAYS = 30

/** A row of the older mentions feed (GET /inbox/mentions) is shown as a notification with this id prefix. */
const MENTION_PREFIX = 'mention:'
export const isMentionRow = (n: Pick<ApiNotification, 'id'>): boolean => n.id.startsWith(MENTION_PREFIX)

const text = (v: unknown): string | null => (typeof v === 'string' && v.trim() ? v : null)

/** The mention's own id (to mark it read in the mentions feed): from a mention row, or from a notification joined to one. */
export function mentionIdOf(n: ApiNotification): string | null {
  return isMentionRow(n) ? n.id.slice(MENTION_PREFIX.length) : text(n.data.mention_id)
}
export const noteIdOf = (n: ApiNotification): string | null => text(n.data.note_id)

/**
 * A mention of the older feed in the notification shape, so one list draws both. `names` gives the author's name
 * when the reader may see the team; otherwise the row says "A teammate".
 */
export function fromMention(m: Mention, names: ReadonlyMap<string, string> = new Map()): ApiNotification {
  return {
    id: `${MENTION_PREFIX}${m.id}`,
    kind: 'mention',
    event: 'mentioned',
    target: { type: 'conversation', id: m.conversation_id },
    actor: { id: m.author_id, name: names.get(m.author_id) ?? null },
    data: { note_id: m.note_id, mention_id: m.id, customer_name: m.customer_name ?? null, excerpt: m.excerpt },
    read: !!m.read_at,
    read_at: m.read_at ?? null,
    created_at: m.created_at,
  }
}

/**
 * The notifications API keeps ids only, so a "mentioned" item has no text of the note. Where the mentions feed has
 * the same note, its excerpt (and the mention's id, to mark both read together) is added.
 */
export function withExcerpts(items: ApiNotification[], byNote: ReadonlyMap<string, Mention>): ApiNotification[] {
  return items.map((n) => {
    if (n.event !== 'mentioned' || isMentionRow(n)) return n
    const m = byNote.get(noteIdOf(n) ?? '')
    if (!m || (n.data.excerpt === m.excerpt && n.data.mention_id === m.id)) return n
    return { ...n, data: { ...n.data, excerpt: m.excerpt, mention_id: m.id, customer_name: text(n.data.customer_name) ?? m.customer_name ?? null } }
  })
}

// ---------- tabs and counts ----------

/**
 * The tabs a person gets. With notifications on: all five. Where they are not turned on yet, the mentions feed
 * (today's bell) still works for someone who may open the inbox: one list, no tabs.
 */
export function availableTabs(on: { notifications: boolean; mentions: boolean }): NotifyTab[] {
  if (on.notifications) return [...NOTIFY_TABS]
  return on.mentions ? ['mention'] : []
}

/**
 * Unread per tab. While the Mentions tab reads the mentions feed (`mentions` is its unread count), that number
 * replaces the notifications' own count of mentions, in the tab and in "All", so the badge and the list agree.
 */
export function tabCounts(unread: NotificationUnread | null, mentions: number | null): Record<NotifyTab, number> {
  const by = unread?.by_kind ?? { mention: 0, assignment: 0, order: 0, system: 0 }
  const clean = (n: number | null | undefined) => (typeof n === 'number' && Number.isFinite(n) && n > 0 ? Math.floor(n) : 0)
  const mention = mentions === null ? clean(by.mention) : clean(mentions)
  const assignment = clean(by.assignment)
  const order = clean(by.order)
  const system = clean(by.system)
  return { all: mention + assignment + order + system, mention, assignment, order, system }
}

/** The counts after these unread rows were read (before the server answers). Never below zero. */
export function afterReading(unread: NotificationUnread | null, kinds: NotifyKind[]): NotificationUnread | null {
  if (!unread) return unread
  const by = { ...unread.by_kind }
  for (const k of kinds) by[k] = Math.max(0, by[k] - 1)
  return { unread: Math.max(0, unread.unread - kinds.length), by_kind: by }
}

// ---------- the list ----------

/** Marks rows read: by id, or every row. Rows already read keep their time. Returns the same array when nothing changed. */
export function applyRead(items: ApiNotification[], ids: ReadonlySet<string> | 'all', at: string): ApiNotification[] {
  let changed = false
  const out = items.map((n) => {
    if (n.read || (ids !== 'all' && !ids.has(n.id))) return n
    changed = true
    return { ...n, read: true, read_at: at }
  })
  return changed ? out : items
}

/** The next page under what is shown, without repeating a row (a new item shifts the pages). */
export function appendPage(items: ApiNotification[], page: ApiNotification[]): ApiNotification[] {
  const seen = new Set(items.map((n) => n.id))
  return [...items, ...page.filter((n) => !seen.has(n.id))]
}

/**
 * A fresh first page against what is shown: rows already there stay where they are and take the server's read state
 * and names; rows that are new come back apart (`incoming`, newest first), for the caller to add at the top now, or
 * when the pointer has left the list.
 */
export function mergeFresh(items: ApiNotification[], fresh: ApiNotification[]): { items: ApiNotification[]; incoming: ApiNotification[] } {
  const byId = new Map(fresh.map((n) => [n.id, n]))
  const shown = new Set(items.map((n) => n.id))
  const newest = items[0]?.created_at ?? ''
  return {
    items: items.map((n) => byId.get(n.id) ?? n),
    // only rows newer than the top one: an older row missing here belongs to a page not loaded yet
    incoming: fresh.filter((n) => !shown.has(n.id) && n.created_at >= newest),
  }
}

export interface NotifyDay<T> { day: string; when: 'today' | 'yesterday' | 'earlier'; items: T[] }

const dayBefore = (day: string): string => new Date(Date.parse(`${day}T00:00:00Z`) - 86_400_000).toISOString().slice(0, 10)

/** The rows under their days on the workspace's clock, in the order given (newest first): today, yesterday, then dates. */
export function notifyDays<T extends { created_at: string }>(items: T[], timeZone: string, now: Date = new Date()): NotifyDay<T>[] {
  const today = todayIn(timeZone, now)
  const yesterday = dayBefore(today)
  const groups: NotifyDay<T>[] = []
  for (const item of items) {
    const at = new Date(item.created_at)
    if (Number.isNaN(at.getTime())) continue
    const day = todayIn(timeZone, at)
    const last = groups[groups.length - 1]
    if (last?.day === day) last.items.push(item)
    else groups.push({ day, when: day === today ? 'today' : day === yesterday ? 'yesterday' : 'earlier', items: [item] })
  }
  return groups
}

/** "Monday, 21 December" for a day older than yesterday (`day` = YYYY-MM-DD), Western digits. */
export function dayHeading(day: string, locale: string): string {
  const at = Date.parse(`${day}T12:00:00Z`)
  return Number.isNaN(at) ? '' : new Intl.DateTimeFormat(intlLocale(locale), { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(at)
}

/** The time of a row on the workspace's clock (the day is its group's heading). */
export const notifyTime = (iso: string, locale: string, timeZone: string): string => formatTime(iso, locale, timeZone)

// ---------- what a row says ----------

export type NotifyTone = 'indigo' | 'neutral' | 'success' | 'danger'
/** A piece of text: a ready value from the API (a name, an order number) or a message to translate. */
export type NotifyPart = { text: string } | { key: string; params?: Record<string, string> }

export interface NotifyText {
  /** A kit icon, or the letter drawn in the circle (the kit has no "at" sign). */
  icon: IconName | null
  glyph: string | null
  tone: NotifyTone
  title: { key: string; params?: Record<string, string> }
  /** The second line, joined with " · ". Empty: no second line. */
  detail: NotifyPart[]
}

/**
 * The words and the icon of an event, from what the API gives: who did it, the customer, the order number, the
 * campaign's name, a note's excerpt. A name the reader may not see (or of something deleted) is simply left out.
 * `number` formats an order number (`orderNo`), `money` an amount in minor units.
 */
export function describeNotification(n: ApiNotification, number: (n: string) => string = (v) => v, money: (m: { amount: number; currency: string }) => string = (m) => String(m.amount / 100)): NotifyText {
  const actor = text(n.actor?.name)
  const customer = text(n.data.customer_name)
  const order = text(n.data.order_number)
  const campaign = text(n.data.campaign_name)
  const parts = (...p: (NotifyPart | null)[]) => p.filter((x): x is NotifyPart => !!x)
  const customerPart = customer ? { text: customer } : null
  const orderPart = order ? { text: number(order) } : null

  switch (n.event) {
    case 'mentioned': {
      // the note's own words, with the customer whose chat it is in, as far as the API gave them
      const quote = text(n.data.excerpt)
      return {
        icon: null, glyph: '@', tone: 'indigo',
        title: actor ? { key: 'notify.event.mentioned.by', params: { name: actor } } : { key: 'notify.event.mentioned.someone' },
        detail: parts(
          quote && customer ? { key: 'notify.detail.quoteFrom', params: { customer, quote } }
            : quote ? { key: 'notify.detail.quote', params: { quote } }
              : customer ? { key: 'notify.detail.inChat', params: { customer } } : null,
        ),
      }
    }
    case 'assigned':
      return {
        icon: 'chat', glyph: null, tone: 'neutral',
        title: { key: 'notify.event.assigned' },
        detail: parts(customerPart, actor ? { key: 'notify.detail.by', params: { name: actor } } : n.data.source === 'auto' || !n.actor ? { key: 'notify.detail.auto' } : null),
      }
    case 'customer_replied':
      return { icon: 'chat', glyph: null, tone: 'indigo', title: customer ? { key: 'notify.event.customerReplied.named', params: { customer } } : { key: 'notify.event.customerReplied.someone' }, detail: [] }
    case 'order_needs_call':
      return {
        icon: 'call', glyph: null, tone: 'indigo', title: { key: 'notify.event.orderNeedsCall' },
        detail: parts(customerPart, orderPart, isCallReason(n.data.reason) ? { key: `board.callReason.${n.data.reason}` } : null),
      }
    case 'deposit_paid': {
      const paid = typeof n.data.amount === 'number' ? money({ amount: n.data.amount, currency: text(n.data.currency) ?? 'EGP' }) : null
      return {
        icon: 'card', glyph: null, tone: 'success', title: { key: 'notify.event.depositPaid' },
        detail: customer && paid && order ? [{ key: 'notify.detail.paidOn', params: { customer, amount: paid, order: number(order) } }] : parts(customerPart, paid ? { text: paid } : null, orderPart),
      }
    }
    case 'order_refused':
      return { icon: 'alert', glyph: null, tone: 'danger', title: { key: 'notify.event.orderRefused' }, detail: parts(customerPart, orderPart) }
    case 'template_approved': {
      const template = text(n.data.template_name)
      return { icon: 'check', glyph: null, tone: 'success', title: { key: 'notify.event.templateApproved' }, detail: parts(template ? { text: template } : null) }
    }
    case 'task_due': {
      const task = text(n.data.task_title)
      return { icon: 'clock', glyph: null, tone: 'indigo', title: { key: 'notify.event.taskDue' }, detail: parts(task ? { text: task } : null) }
    }
    case 'delivery_failed':
      return { icon: 'truck', glyph: null, tone: 'danger', title: { key: 'notify.event.deliveryFailed' }, detail: parts(customerPart, orderPart, { key: 'notify.detail.failedAttempt' }) }
    case 'campaign_finished': {
      const failed = n.data.status === 'failed'
      const key = `notify.event.${failed ? 'campaignFailed' : 'campaignFinished'}`
      return { icon: 'megaphone', glyph: null, tone: failed ? 'danger' : 'neutral', title: campaign ? { key: `${key}.named`, params: { name: campaign } } : { key: `${key}.unnamed` }, detail: [] }
    }
    case 'daily_summary':
      return { icon: 'results', glyph: null, tone: 'neutral', title: { key: 'notify.event.dailySummary' }, detail: [] }
    default:
      // an event this build does not know yet: it still shows, with its time and where it leads
      return { icon: 'bell', glyph: null, tone: 'neutral', title: { key: 'notify.event.other' }, detail: parts(customerPart, orderPart) }
  }
}

// ---------- where a row leads ----------

export interface NotifyRoute { path: string; query?: Record<string, string> }
export interface NotifyAccess { can: (permission: string) => boolean; enabled: (feature: 'inbox' | 'orders' | 'campaigns' | 'crm') => boolean; /** Delivery rescue is on here (feature `couriers`). */ rescues?: boolean }

/** The screen a target opens on, with what it takes to open it there. */
const TARGETS = {
  conversation: { permission: 'inbox.conversations.view', feature: 'inbox', route: (id: string): NotifyRoute => ({ path: '/inbox', query: { c: id } }) },
  order: { permission: 'orders.orders.view', feature: 'orders', route: (id: string): NotifyRoute => ({ path: `/orders/${encodeURIComponent(id)}` }) },
  campaign: { permission: 'campaigns.campaigns.view', feature: 'campaigns', route: (id: string): NotifyRoute => ({ path: `/campaigns/${encodeURIComponent(id)}` }) },
  // the templates screen needs only its permission
  template: { permission: 'whatsapp.templates.view', feature: null, route: (id: string): NotifyRoute => ({ path: '/settings/whatsapp', query: { tab: 'templates', template: id } }) },
  // the tasks page opens the task by its id
  task: { permission: 'contacts.tasks.view', feature: 'crm', route: (id: string): NotifyRoute => ({ path: '/contacts/tasks', query: { task: id } }) },
} as const

/**
 * Where a row leads, or null when it leads nowhere this person can open (no target, a role without the screen, a
 * feature that is off): then the row is not a link.
 */
export function notifyRoute(n: ApiNotification, access: NotifyAccess): NotifyRoute | null {
  const target = n.target
  if (!target?.id) return null
  const rule = (TARGETS as Record<string, (typeof TARGETS)[keyof typeof TARGETS] | undefined>)[target.type]
  if (!rule || !access.can(rule.permission) || (rule.feature && !access.enabled(rule.feature))) return null
  return rule.route(target.id)
}

/**
 * The one button of a row, as drawn: a paid deposit is one press from confirming its order (while the row is unread: later
 * the order has moved on), a delivery problem leads to the rescue list, an order that needs a call to the order. Null
 * where there is nothing to do from here, or this person may not.
 */
export type NotifyButton = { key: string; to: NotifyRoute; confirm?: undefined } | { key: string; confirm: string; to?: undefined }
export function notifyAction(n: ApiNotification, route: NotifyRoute | null, access: Pick<NotifyAccess, 'can' | 'rescues'>): NotifyButton | null {
  if (!route || n.target?.type !== 'order') return null
  if (n.event === 'deposit_paid' && !n.read && access.can('orders.orders.confirm')) return { key: 'notify.action.confirm', confirm: n.target.id }
  if (n.event === 'delivery_failed' && access.rescues) return { key: 'notify.action.rescue', to: { path: '/orders/returns' } }
  return ['delivery_failed', 'order_needs_call', 'deposit_paid'].includes(n.event) ? { key: 'notify.action.openOrder', to: route } : null
}
