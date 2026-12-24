import { describe, expect, it } from 'vitest'
import { commandGroups, parseCommandQuery } from '../../layers/ui/utils/command'
import { searchItems, searchText, type SearchResult, type SearchWords } from '../../app/utils/search'

const words: SearchWords = {
  groups: { customers: 'Customers', orders: 'Orders', conversations: 'Conversations' }, noName: 'No name', closed: 'Closed',
  number: (n) => n.replace('#', ''), phone: (p) => `+${p}`, money: (m) => `EGP ${m.amount / 100}`, status: (s) => ({ tone: 'info', label: s }), when: () => 'today', unread: (n) => `${n} unread`,
}
const found: SearchResult = {
  customers: [{ id: 'c1', name: 'Mona', phone: '2010', conversation_id: null }, { id: 'c2', name: null, phone: '2011', conversation_id: null }],
  orders: [{ id: 'o1', number: '#1048', status: 'confirming', total: 125000, currency: 'EGP', customer_name: 'Mona', placed_at: null }],
  conversations: [{ id: 'v1', contact_id: 'c1', contact_name: 'Mona', status: 'open', unread_count: 2, last_message_at: '2026-12-23T10:00:00Z' }],
}
const ids = (raw: string, r = found) => searchItems(r, parseCommandQuery(raw), words).map((i) => i.id)

describe('the command bar\'s search', () => {
  it('asks from two characters, and never for actions', () => {
    expect(searchText(parseCommandQuery('m'))).toBeNull()
    expect(searchText(parseCommandQuery('# 1'))).toBeNull()
    expect(searchText(parseCommandQuery('> conf'))).toBeNull()
    expect(searchText(parseCommandQuery('#1048'))).toBe('1048')
    expect(searchText(parseCommandQuery('x'.repeat(300)))).toHaveLength(100)
  })
  it('puts people first for words and orders first for digits', () => {
    expect(ids('mona')).toEqual(['customer:c1', 'customer:c2', 'order:o1', 'conversation:v1'])
    expect(ids('1048')[0]).toBe('order:o1')
    expect(ids('#1048')).toEqual(['order:o1'])
    expect(ids('@mona')).toEqual(['customer:c1', 'customer:c2', 'conversation:v1'])
  })
  it('lists nothing of a section this person may not see', () => {
    expect(ids('mona', { customers: null, orders: null, conversations: null })).toEqual([])
  })
  it('names a customer without a name by the number, and keeps numbers whole', () => {
    const items = searchItems(found, parseCommandQuery('mona'), words)
    expect(items[1]).toMatchObject({ label: '\u2066+2011\u2069', hint: undefined })
    expect(items[2]).toMatchObject({ label: '\u2066#1048\u2069 · \u2068EGP 1250\u2069', to: '/orders/o1' })
    expect(JSON.stringify(items.map((i) => i.to))).not.toContain('Mona')
  })
  it('comes before pages and actions, three in a group', () => {
    const many = { ...found, customers: Array.from({ length: 5 }, (_, i) => ({ id: `c${i}`, name: `Mona ${i}`, phone: '2010', conversation_id: null })) }
    const query = parseCommandQuery('mona')
    const groups = commandGroups([{ id: 'p', kind: 'page', group: 'Pages', label: 'Mona page' }], query, searchItems(many, query, words))
    expect(groups.map((g) => g.title)).toEqual(['Customers', 'Orders', 'Conversations', 'Pages'])
    expect(groups[0]!.items).toHaveLength(3)
  })
})
