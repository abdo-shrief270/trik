import { afterEach, describe, expect, it, vi } from 'vitest'
import { parseSiteKey } from '../../layers/auth/utils/botCheck'

/** The bot check's site key (#364): one from this server's edge, or none; anything else is none. */
describe('the site key', () => {
  it('is a key or nothing', () => {
    expect(parseSiteKey('0x4AAAAAAAexample_-1')).toBe('0x4AAAAAAAexample_-1')
    for (const v of ['', 'short', '<!DOCTYPE html>', '{$TURNSTILE_SITE_KEY}', null, undefined, 5, {}]) expect(parseSiteKey(v)).toBeNull()
  })

  const answer = (body: string, status = 200) => vi.fn(async () => new Response(body, { status }))
  async function fresh() {
    vi.resetModules()
    return (await import('../../layers/auth/utils/botCheck')).botCheckSiteKey
  }
  afterEach(() => vi.unstubAllGlobals())

  it('is asked for once', async () => {
    const f = answer('{"siteKey":"0x4AAAAAAAexample"}')
    vi.stubGlobal('fetch', f)
    const key = await fresh()
    expect([await key(''), await key('')]).toEqual(['0x4AAAAAAAexample', '0x4AAAAAAAexample'])
    expect(f).toHaveBeenCalledTimes(1)
  })

  it('is none where nobody set one: an empty key, the app\'s own page, a 404', async () => {
    for (const f of [answer('{"siteKey":""}'), answer('<!DOCTYPE html><html></html>'), answer('not found', 404)]) {
      vi.stubGlobal('fetch', f)
      const key = await fresh()
      expect(await key('')).toBeNull()
      expect(await key('')).toBeNull()
      expect(f).toHaveBeenCalledTimes(1)
    }
  })

  it('is asked for again after an answer that never came, and when the API wants a check this page doesn\'t have', async () => {
    const f = vi.fn().mockRejectedValueOnce(new TypeError('offline')).mockResolvedValueOnce(new Response('{"siteKey":""}')).mockResolvedValueOnce(new Response('{"siteKey":"0x4AAAAAAAexample"}'))
    vi.stubGlobal('fetch', f)
    const key = await fresh()
    expect(await key('')).toBeNull()
    expect(await key('')).toBeNull()
    expect(await key('', true)).toBe('0x4AAAAAAAexample')
    expect(f).toHaveBeenCalledTimes(3)
  })
})
