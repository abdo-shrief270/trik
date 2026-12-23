import { describe, expect, it } from 'vitest'
import { addWords, metaErrorKey, metaLoginUrl, moveRule, rememberMeta, ruleErrors, ruleForm, siteOrigin, takeMeta, widgetBody, widgetErrors, widgetForm, type CommentRule } from '../../layers/settings/utils/social'

describe('comment rules (S11)', () => {
  it('needs a name and an answer', () => {
    const f = ruleForm(null)
    expect(ruleErrors(f)).toEqual({ name: 'required', reply: 'required' })
    expect(ruleErrors({ ...f, name: 'x', publicReplies: ['hi'] })).toEqual({})
  })
  it('splits words by both commas, without repeats, up to the limit', () => {
    expect(addWords(['Price'], 'price، size, colour', 3, 60)).toEqual(['Price', 'size', 'colour'])
    expect(addWords([], 'toolong', 5, 3)).toEqual([])
  })
  it('sends only the positions that changed', () => {
    const rules = [{ id: 'a', position: 0 }, { id: 'b', position: 1 }, { id: 'c', position: 2 }] as CommentRule[]
    expect(moveRule(rules, 'c', -1).changed).toEqual([{ id: 'c', position: 1 }, { id: 'b', position: 2 }])
    expect(moveRule(rules, 'a', -1).changed).toEqual([])
  })
})

describe('Facebook login', () => {
  it('has no link before the app is set up', () => {
    expect(metaLoginUrl({ app_id: '1', redirect_uri: null, state: 's' } as never)).toBeNull()
    expect(metaErrorKey('connect-expired')).toContain('connect-expired')
    expect(metaErrorKey('x')).toBeNull()
  })
  it('takes back only the session this tab started, once', () => {
    const box = new Map<string, string>()
    const store = { getItem: (k: string) => box.get(k) ?? null, setItem: (k: string, v: string) => void box.set(k, v), removeItem: (k: string) => void box.delete(k) }
    rememberMeta(store, 'w', { id: '1', state: 'mine' })
    expect(takeMeta(store, 'w', 'theirs')).toBeNull()
    rememberMeta(store, 'w', { id: '1', state: 'mine' })
    expect(takeMeta(store, 'w', 'mine')).toEqual({ id: '1', state: 'mine' })
    expect(takeMeta(store, 'w', 'mine')).toBeNull()
  })
})

describe('website chat (S12)', () => {
  it('keeps an address as the origin the API matches', () => {
    expect(siteOrigin('shop.com/page?x=1')).toBe('https://shop.com')
    expect(siteOrigin('http://shop.com')).toBeNull()
    expect(siteOrigin('http://localhost:3000')).toBe('http://localhost:3000')
    expect(siteOrigin('https://user@shop.com')).toBeNull()
    expect(siteOrigin('shop')).toBeNull()
  })
  it('asks for a name and one good site', () => {
    const f = widgetForm(null)
    expect(widgetErrors(f)).toEqual({ name: 'required', none: true })
    expect(widgetErrors({ ...f, name: 'x', sites: ['shop.com', '???'] })).toEqual({ sites: [null, 'invalid'] })
    expect(widgetBody({ ...f, name: ' x ', sites: ['shop.com', 'https://shop.com/a'] })).toMatchObject({ name: 'x', allowed_origins: ['https://shop.com'] })
  })
})
