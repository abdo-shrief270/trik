import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

/** Every message as [key, text]. */
function messages(node: unknown, prefix = ''): [string, string][] {
  if (typeof node === 'string') return [[prefix, node]]
  if (node && typeof node === 'object') return Object.entries(node).flatMap(([k, v]) => messages(v, prefix ? `${prefix}.${k}` : k))
  return []
}

describe('locale files', () => {
  // vue-i18n reads { } | @ as syntax: a literal {{1}} in copy breaks the whole locale at build time (it did).
  it.each([['ar', ar], ['en', en]] as const)('every %s message compiles', (_lang, locale) => {
    const broken: string[] = []
    for (const [key, text] of messages(locale)) {
      baseCompile(text, { onError: () => broken.push(key) })
    }
    expect(broken).toEqual([])
  })

  it('has the same keys in Arabic and English', () => {
    const keys = (l: unknown) => messages(l).map(([k]) => k).sort()
    expect(keys(ar)).toEqual(keys(en))
  })

  // A key that is not in the files shows as itself ("reports.period") to the seller, and nothing else fails.
  it('has every key the code asks for by name', () => {
    const known = new Set(messages(en).flatMap(([k]) => k.split('.').map((_, i, all) => all.slice(0, i + 1).join('.'))))
    const missing = ['app', 'layers'].flatMap((root) => (readdirSync(root, { recursive: true }) as string[])
      .filter((f) => /\.(vue|ts)$/.test(f))
      .flatMap((f) => {
        const source = readFileSync(join(root, f), 'utf8').replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->|^\s*\/\/.*$/gm, '') // examples in comments
        return [...source.matchAll(/(?<![\w.])\$?t\(\s*'([\w-]+(?:\.[\w-]+)*)'/g)].map((m) => m[1]!).filter((k) => !known.has(k)).map((k) => `${k} (${join(root, f)})`)
      }))
    expect(missing).toEqual([])
  })
})
