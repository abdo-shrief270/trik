import { describe, expect, it } from 'vitest'
import { afterReading, appendPage, applyRead, availableTabs, describeNotification, fromMention, notifyDays, mentionIdOf, mergeFresh, notifyAction, notifyRoute, tabCounts, withExcerpts, type ApiNotification } from '../../layers/inbox/utils/notifications'
import { asEvent } from '../../app/utils/realtime'

const n = (id: string, over: Partial<ApiNotification> = {}): ApiNotification => ({ id, kind: 'order', event: 'delivery_failed', target: { type: 'order', id: 'o1' }, actor: null, data: {}, read: false, read_at: null, created_at: `2026-12-23T0${id}:00:00Z`, ...over })
const mention = { id: 'm1', note_id: 'n1', conversation_id: 'c1', author_id: 'u1', excerpt: 'call her', read_at: null, created_at: '2026-12-23T09:00:00Z', customer_name: 'Mona' } as never
const unread = { unread: 3, by_kind: { mention: 1, assignment: 0, order: 2, system: 0 } }

describe('notifications: tabs and counts', () => {
  it('is the mentions list alone where notifications are off', () => {
    expect(availableTabs({ notifications: false, mentions: true })).toEqual(['mention'])
    expect(availableTabs({ notifications: false, mentions: false })).toEqual([])
    expect(availableTabs({ notifications: true, mentions: false })).toHaveLength(5)
  })
  it('counts mentions from the feed the tab reads', () => {
    expect(tabCounts(unread, 4)).toMatchObject({ all: 6, mention: 4, order: 2 })
    expect(tabCounts(null, null).all).toBe(0)
    expect(afterReading(unread, ['order', 'order', 'order'])).toMatchObject({ unread: 0, by_kind: { order: 0 } })
  })
})

describe('notifications: the list', () => {
  it('marks read once, and says when nothing changed', () => {
    const items = [n('1'), n('2', { read: true })]
    expect(applyRead(items, new Set(['1']), 'now')[0]).toMatchObject({ read: true, read_at: 'now' })
    expect(applyRead(items, new Set(['2']), 'now')).toBe(items)
  })
  it('holds new rows apart, and does not take an older page for news', () => {
    const { items, incoming } = mergeFresh([n('5')], [n('6'), n('5', { read: true }), n('4')])
    expect(items[0]?.read).toBe(true)
    expect(incoming.map((x) => x.id)).toEqual(['6'])
    expect(appendPage([n('5')], [n('5'), n('4')]).map((x) => x.id)).toEqual(['5', '4'])
  })
  it('groups by the workspace\'s day, not the browser\'s', () => {
    const at = new Date('2026-12-23T10:00:00Z')
    const groups = notifyDays([{ created_at: '2026-12-22T22:30:00Z' }, { created_at: '2026-12-22T21:00:00Z' }], 'Africa/Cairo', at)
    expect(groups.map((g) => g.when)).toEqual(['today', 'yesterday'])
  })
})

describe('notifications: a row', () => {
  const all = { can: () => true, enabled: () => true }
  it('leads only where the person may go', () => {
    expect(notifyRoute(n('1'), all)).toEqual({ path: '/orders/o1' })
    expect(notifyRoute(n('1'), { can: () => false, enabled: () => true })).toBeNull()
    expect(notifyRoute(n('1', { target: null }), all)).toBeNull()
    expect(notifyAction(n('1'), { path: '/orders/o1' })?.key).toBe('notify.action.openOrder')
    expect(notifyAction(n('1', { event: 'assigned' }), null)).toBeNull()
  })
  it('borrows the note\'s words from the mentions feed', () => {
    const row = fromMention(mention, new Map([['u1', 'Karim']]))
    expect(mentionIdOf(row)).toBe('m1')
    expect(describeNotification(row).title).toEqual({ key: 'notify.event.mentioned.by', params: { name: 'Karim' } })
    const [joined] = withExcerpts([n('1', { event: 'mentioned', kind: 'mention', data: { note_id: 'n1' } })], new Map([['n1', mention]]))
    expect(joined?.data).toMatchObject({ excerpt: 'call her', mention_id: 'm1' })
  })
  it('still shows an event this build does not know', () => {
    expect(describeNotification(n('1', { event: 'later' as never })).title.key).toBe('notify.event.other')
  })
  it('hears the API\'s live hints', () => {
    expect(asEvent({ type: 'notification.created', workspace_id: 'w' })?.type).toBe('notification.created')
    expect(asEvent({ type: 'notification.read' })?.type).toBe('notification.read')
  })
})
