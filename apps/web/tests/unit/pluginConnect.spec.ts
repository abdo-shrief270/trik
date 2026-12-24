import { describe, expect, it } from 'vitest'
import { pluginRequest, pluginReturn } from '../../layers/settings/utils/pluginConnect'

const back = 'https://shop.example/wp-admin/admin.php?page=trik-woocommerce'
const ask = { site: 'https://shop.example', return: back, state: 's'.repeat(40), challenge: 'c'.repeat(43) }

describe('the WordPress plugin asks to connect', () => {
  it('reads a whole request, and shows the site by its host and folder', () => {
    expect(pluginRequest(ask)).toEqual({ site: 'https://shop.example', host: 'shop.example', return_url: back, state: ask.state, challenge: ask.challenge })
    expect(pluginRequest({ ...ask, site: 'https://shop.example/store/' })?.host).toBe('shop.example/store')
  })

  it('refuses a link with a part missing, broken, or that would come back to another site', () => {
    for (const change of [{ site: '' }, { site: 'http://shop.example' }, { site: 'javascript:alert(1)' }, { site: 'https://shop.example@evil.example' }, { return: 'https://evil.example/wp-admin/admin.php?page=trik-woocommerce' }, { return: 'nope' }, { state: 'short' }, { state: ['a', 'b'] }, { challenge: `${'c'.repeat(42)}&` }]) {
      expect(pluginRequest({ ...ask, ...change }), JSON.stringify(change)).toBeNull()
    }
    expect(pluginRequest({})).toBeNull()
  })

  it('goes back only to the page that asked, with the code', () => {
    const request = pluginRequest(ask)!
    expect(pluginReturn(`${back}&trik_code=x&trik_state=y`, request)).toBe(`${back}&trik_code=x&trik_state=y`)
    expect(pluginReturn('https://evil.example/?trik_code=x', request)).toBeNull()
    expect(pluginReturn(undefined, request)).toBeNull()
  })
})
