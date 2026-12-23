import { describe, expect, it } from 'vitest'
import {
  asWebchatHandoffUrl, asWebchatLive, asWebchatMessages, asWebchatSession, checkWebchatText, createWebchatTokenStore, findWebchatEcho, isWebchatHostOpen, isWidgetKey, mergeWebchatMessages, newWebchatReplies,
  webchatFailureOf, webchatGreeting, webchatParentMessage, webchatParentOrigin, webchatPollDelay, webchatPostTarget, webchatSendOutcome, webchatUrl, webchatWaitSeconds, widgetLang, type WebchatMessage,
} from '../../layers/inbox/utils/webchat'

const KEY = 'm4k8z2c7p1q9x3vb'
const msg = (id: string, from: 'visitor' | 'business', text: string, at = `2026-12-23T10:0${id}:00Z`): WebchatMessage => ({ id, from, text, created_at: at })

describe('website chat: address and parsing', () => {
  it('accepts only a widget key and never builds a path from anything else', () => {
    expect(isWidgetKey(KEY)).toBe(true)
    for (const bad of ['', 'short', `${KEY}/..`, KEY.toUpperCase(), 'iiiiiiiiiiiiiiii', null]) expect(isWidgetKey(bad)).toBe(false)
    expect(webchatUrl('https://api.example.test/v1', KEY, 'messages', { after: 'a&b', x: null })).toBe(`https://api.example.test/webchat/${KEY}/messages?after=a%26b`)
    expect([widgetLang('en'), widgetLang('fr'), widgetLang(['en'])]).toEqual(['en', 'ar', 'en'])
  })
  it('drops what is not as expected', () => {
    expect(asWebchatSession({ data: { visitor_token: '' } })).toBeNull()
    expect(asWebchatSession({ data: { visitor_token: 't', realtime: { token: 'x', channel: 'inbox:1' } } })?.realtime).toBeNull()
    expect(asWebchatMessages({ data: [{ id: '1', from: 'admin', created_at: 'x' }, msg('1', 'business', 'hi')] })).toHaveLength(1)
    expect(asWebchatLive({ type: 'other', message: msg('1', 'business', 'hi') })).toBeNull()
    expect(webchatGreeting({ greeting: { ar: null, en: 'Hi' } }, 'ar')).toBe('Hi')
  })
  it('opens WhatsApp links only', () => {
    expect(asWebchatHandoffUrl({ data: { url: 'https://wa.me/20100?text=ref' } })).toContain('https://wa.me/')
    for (const url of ['http://wa.me/1', 'https://wa.me.evil.test/1', 'https://user@wa.me/1', 'javascript:alert(1)', 'https://evil.test/wa.me']) expect(asWebchatHandoffUrl({ data: { url } })).toBeNull()
  })
})

describe('website chat: messages', () => {
  it('merges by id in time order and counts only the shop\'s new replies', () => {
    const a = [msg('1', 'visitor', 'hi')]
    const next = mergeWebchatMessages(a, [msg('3', 'business', 'c'), msg('2', 'business', 'b')])
    expect(next.map((m) => m.id)).toEqual(['1', '2', '3'])
    expect(mergeWebchatMessages(a, [msg('1', 'visitor', 'hi')])).toBe(a)
    expect(newWebchatReplies(a, next).map((m) => m.id)).toEqual(['2', '3'])
  })
  it('finds a message that arrived although its answer was lost, once', () => {
    const at = Date.parse('2026-12-23T10:01:10Z')
    const list = [msg('1', 'visitor', 'price?')]
    expect(findWebchatEcho(list, { text: ' price? ', at })?.id).toBe('1')
    expect(findWebchatEcho(list, { text: 'price?', at }, new Set(['1']))).toBeNull()
    expect(findWebchatEcho(list, { text: 'price?', at: at + 600_000 })).toBeNull()
  })
  it('checks a text as the API does', () => {
    expect(checkWebchatText(' ')).toBe('empty')
    expect(checkWebchatText('🌟'.repeat(2000))).toBeNull()
    expect(checkWebchatText('a'.repeat(2001))).toBe('too-long')
    expect(checkWebchatText('www.a www.b http://c https://d')).toBe('too-many-links')
  })
})

describe('website chat: failures, polling and the embedding page', () => {
  it('never resends by itself after a network failure', () => {
    expect(webchatSendOutcome({ status: 0, code: 'network' }, false)).toEqual({ action: 'fail', reason: 'network' })
    expect(webchatSendOutcome({ status: 401, code: 'visitor-token-invalid' }, false)).toEqual({ action: 'renew' })
    expect(webchatSendOutcome({ status: 401, code: 'visitor-token-invalid' }, true)).toEqual({ action: 'fail', reason: 'refused' })
    expect(webchatFailureOf({ status: 403, code: 'origin-not-allowed' })).toBe('origin')
  })
  it('slows down when quiet, hidden, live or refused', () => {
    const s = { visible: true, live: false, quietFor: 0, failures: 0 }
    expect(webchatPollDelay(s)).toBe(5_000)
    expect(webchatPollDelay({ ...s, quietFor: 600_000 })).toBe(20_000)
    expect(webchatPollDelay({ ...s, visible: false })).toBe(60_000)
    expect(webchatPollDelay({ ...s, failures: 9 })).toBe(120_000)
    expect(webchatPollDelay({ ...s, retryAfter: 300 })).toBe(300_000)
    expect(webchatWaitSeconds(undefined)).toBe(30)
  })
  it('keeps the token in memory where storage is blocked', () => {
    const store = createWebchatTokenStore(KEY, () => { throw new Error('blocked') })
    store.set('t')
    expect([store.get(), store.persistent]).toEqual(['t', false])
  })
  it('tells the unread count to a known origin only', () => {
    const origin = webchatParentOrigin('https://shop.example.test/p?x=1')
    expect(origin).toBe('https://shop.example.test')
    expect(webchatPostTarget(webchatParentMessage('unread', 3), null)).toBeNull()
    expect(webchatPostTarget(webchatParentMessage('close'), null)).toBe('*')
    expect(isWebchatHostOpen({ source: 'trik-webchat-host', type: 'open' }, 'https://evil.test', origin)).toBe(false)
    expect(isWebchatHostOpen({ source: 'trik-webchat-host', type: 'open' }, origin!, origin)).toBe(true)
  })
})
