import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { arabicPlural } from '../../layers/ui/utils/arabicPlural'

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

  // "1 messages": a text with "one | many" needs the count beside its params, or vue-i18n takes the first form
  it('gets the count wherever a text has more than one form', () => {
    const forms = new Set(messages(en).filter(([, text]) => text.includes(' | ')).map(([k]) => k))
    const wrong = ['app', 'layers'].flatMap((root) => (readdirSync(root, { recursive: true }) as string[]).filter((f) => /\.(vue|ts)$/.test(f)).flatMap((f) => {
      const source = readFileSync(join(root, f), 'utf8')
      return [...source.matchAll(/\bt\((?:[^'(){}]*\?\s*)?'([\w.-]+)'(?:\s*:\s*'([\w.-]+)')?\s*(,\s*\{|\))/g)].filter((m) => {
        if (!forms.has(m[1]!) && !forms.has(m[2] ?? '')) return false
        if (m[3] === ')') return true
        let depth = 1
        let i = m.index + m[0].length
        for (; depth > 0; i++) depth += source[i] === '{' ? 1 : source[i] === '}' ? -1 : 0
        const raw = /\bn(?::\s*[\w.]+(?:\.(?:length|size))?)?\s*[,}]/.test(source.slice(m.index + m[0].length, i)) // a bare number counts by itself
        return source[i] !== ',' && !raw
      }).map((m) => `${m[1]} (${join(root, f)})`)
    }))
    expect(wrong).toEqual([])
  })

  it('counts in Arabic as Arabic does', () => {
    expect([0, 1, 2, 3, 10, 11, 100, 103].map((n) => arabicPlural(n, 4))).toEqual([3, 0, 1, 2, 2, 3, 3, 2])
    expect([0, 1, 2, 7].map((n) => arabicPlural(n, 2, (choice) => (choice === 1 ? 0 : 1)))).toEqual([1, 0, 1, 1])
  })

  it('has no word with two plural endings', () => {
    expect(messages(ar).filter(([, text]) => /واحدات|طلبينات|طلباتات/.test(text)).map(([k]) => k)).toEqual([])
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
