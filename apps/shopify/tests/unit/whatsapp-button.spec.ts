import { readFileSync, readdirSync } from 'node:fs'
import { Liquid } from 'liquidjs'
import { describe, expect, it } from 'vitest'

const folder = 'extensions/whatsapp-button'
const block = readFileSync(`${folder}/blocks/whatsapp-button.liquid`, 'utf8')
const json = (file: string) => JSON.parse(readFileSync(`${folder}/locales/${file}`, 'utf8')) as { button: Record<string, string> }

function show(address: unknown, { language = 'en.default', settings = {}, editing = false } = {}): string {
  const engine = new Liquid()
  engine.registerFilter('t', (key: string) => json(`${language}.json`).button[key.replace('button.', '')])
  return engine.parseAndRenderSync(block.replace(/\{% schema %\}[\s\S]*\{% endschema %\}/, ''), {
    app: { metafields: { trik: { chat_url: address === undefined ? undefined : { value: address } } } },
    block: { settings: { side: 'end', text: '', ...settings }, shopify_attributes: '' }, request: { design_mode: editing },
  }).trim()
}

describe('the theme\'s WhatsApp button', () => {
  it('opens the address Trik gave, in the shopper\'s language', () => {
    expect(show('https://wa.me/201012345678')).toContain('href="https://wa.me/201012345678"')
    expect(show('https://wa.me/201012345678')).toContain('>Ask us on WhatsApp</a>')
    expect(show('https://wa.me/201012345678', { language: 'ar' })).toContain('>اسألنا على WhatsApp</a>')
    expect(show('https://wa.me/1', { settings: { text: ' Talk to us ', side: 'start' } })).toMatch(/trik-whatsapp--start[\s\S]*>Talk to us<\/a>/)
  })

  it('shows nothing to shoppers until a number is connected, and says why in the theme editor', () => {
    expect(show(undefined)).toBe('')
    expect(show('')).toBe('')
    expect(show(undefined, { editing: true })).toContain('Connect your WhatsApp number in Trik')
  })

  it('never writes an address or words that are not what they say', () => {
    expect(show('javascript:alert(1)')).toBe('')
    expect(show('https://wa.me/1?a="><script>')).not.toContain('<script>')
    expect(show('https://wa.me/1', { settings: { text: '<img src=x onerror=alert(1)>' } })).not.toContain('<img')
  })

  it('runs no script and has every word in both languages', () => {
    expect(readdirSync(`${folder}/assets`)).toEqual(['whatsapp-button.css'])
    expect(block).not.toContain('<script')
    expect(Object.keys(json('ar.json').button)).toEqual(Object.keys(json('en.default.json').button))
    expect(Object.keys(json('ar.schema.json').button)).toEqual(Object.keys(json('en.default.schema.json').button))
    const schema = JSON.parse(/\{% schema %\}([\s\S]*)\{% endschema %\}/.exec(block)![1]!) as { name: string; settings: { label: string }[] }
    for (const label of [schema.name, ...schema.settings.map((s) => s.label)]) expect(json('en.default.schema.json').button[label.replace('t:button.', '')]).toBeTruthy()
    expect(json('en.default.schema.json').button.name!.length).toBeLessThan(25) // Shopify's limit
  })
})
