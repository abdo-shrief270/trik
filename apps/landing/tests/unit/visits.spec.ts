import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { asksForPrivacy, firstEvent, sourceIn, sourceName } from '../../app/utils/visits'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const repo = join(import.meta.dirname, '../../../..')
const read = (file: string) => readFileSync(join(repo, file), 'utf8')
const { names } = JSON.parse(read('packages/contracts/site-source-names.json')) as { names: [string, string | null][] }

describe('the link a visit came through', () => {
  it.each(names)('reads the name %j as %j, like Trik HQ and the API', (typed, clean) => {
    expect(sourceName(typed)).toBe(clean)
  })

  it.each([
    ['?r=reel1', 'reel1'],
    ['?fbclid=IwAR0abc&r=Reel1', 'reel1'],
    ['?r=reel1&utm_source=facebook&utm_campaign=x', 'reel1'], // the short name wins
    ['?utm_source=instagram&utm_medium=social&utm_campaign=reel1', 'instagram-reel1'],
    ['?utm_campaign=reel1', 'reel1'],
    ['?utm_source=chatgpt.com', 'chatgpt-com'],
    ['?utm_source=facebook&utm_campaign=120210000000000001', 'facebook'], // an advert's number is no name
    [`?utm_source=facebook&utm_campaign=${'long-'.repeat(7)}`, 'long-long-long-long-long-long-long'], // too long together
    ['?r=%D8%B1%D9%8A%D9%84', null],
    ['?r=', null],
    ['', null],
    ['?r=%E0%A4', null], // a broken address
  ])('finds it in %s', (search, source) => {
    expect(sourceIn(search)).toBe(source)
  })

  it('is said in the WhatsApp message, first and shortly, in both languages', () => {
    for (const { whatsapp } of [ar, en]) {
      expect(whatsapp.messageFrom.indexOf('{source}')).toBeLessThan(45)
      expect(whatsapp.messageFrom.replace('{source}', 'reel1').length).toBeLessThan(120)
      expect(whatsapp.messageAboutFrom).toContain('{topic}')
    }
  })
})

describe('what is counted', () => {
  it('counts arriving from elsewhere as a visit, a new tab of the site as a page, and coming back as nothing', () => {
    const site = 'https://trik.chat'
    expect(firstEvent('navigate', '', site)).toBe('visit')
    expect(firstEvent('navigate', 'https://l.facebook.com/', site)).toBe('visit')
    expect(firstEvent('navigate', 'https://trik.chat.example/', site)).toBe('visit')
    expect(firstEvent(undefined, 'not an address', site)).toBe('visit')
    expect(firstEvent('navigate', 'https://trik.chat/pricing', site)).toBe('page')
    expect(firstEvent('reload', 'https://l.facebook.com/', site)).toBeNull()
    expect(firstEvent('back_forward', '', site)).toBeNull()
  })

  it('leaves out whoever asked not to be tracked', () => {
    expect(asksForPrivacy({ doNotTrack: '1' })).toBe(true)
    expect(asksForPrivacy({ doNotTrack: null, globalPrivacyControl: true })).toBe(true)
    expect(asksForPrivacy({ doNotTrack: '0', globalPrivacyControl: false })).toBe(false)
    expect(asksForPrivacy({})).toBe(false)
  })

  it('keeps nothing on the device and asks no other site: what the privacy page promises', () => {
    const code = ['app/plugins/visits.client.ts', 'app/utils/visits.ts', 'app/composables/useSource.ts'].map((f) => read(`apps/landing/${f}`)).join('\n')
    expect(code).not.toMatch(/localStorage|sessionStorage|indexedDB|document\.cookie|useCookie|userAgent|https?:\/\/(?!wa\.me)/)
    expect(code).toContain("credentials: 'omit'")
  })

  it('goes through the site\'s own address: the edge passes that one path to the API, and the pages may still talk to nobody else', () => {
    const endpoint = /NUXT_PUBLIC_SITE_EVENTS_URL=(\S+)/.exec(read('infra/edge/Dockerfile'))?.[1]
    expect(endpoint).toBe('/v1/site/events')
    const site = /\n\{\$LANDING_DOMAIN\} \{[\s\S]*?\n\}\n/.exec(read('infra/edge/Caddyfile'))![0]
    expect(site).toContain(`path ${endpoint}\n`)
    expect(site).toContain("connect-src 'self';")
    expect(site.match(/reverse_proxy/g)).toHaveLength(1)
    expect(read('packages/contracts/openapi/trik.v1.yaml')).toContain(`\n  ${endpoint!.replace('/v1', '')}:\n`)
  })
})
