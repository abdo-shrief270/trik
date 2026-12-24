import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import { arabicPlural } from '../../../web/layers/ui/utils/arabicPlural'
import { FEATURE_AREAS, FEATURE_STATES, RULES, SELLER_VIEWS, STAGES } from '../../app/utils/features'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

type Tree = { [k: string]: string | Tree }
const flat = (node: Tree, prefix = ''): [string, string][] => Object.entries(node).flatMap(([k, v]) => (typeof v === 'string' ? [[prefix + k, v] as [string, string]] : flat(v, `${prefix}${k}.`)))
const words = { en: new Map(flat(en as Tree)), ar: new Map(flat(ar as Tree)) }
const app = join(import.meta.dirname, '../../app')
const files = readdirSync(app, { recursive: true, encoding: 'utf8' }).filter((f) => /\.(vue|ts)$/.test(f) && !f.startsWith('types')).map((f) => [f, readFileSync(join(app, f), 'utf8')] as const)
const sources = files.map(([, source]) => source)

describe('every string on screen', () => {
  it('exists in both languages', () => {
    expect([...words.en.keys()].filter((k) => !words.ar.has(k))).toEqual([])
    expect([...words.ar.keys()].filter((k) => !words.en.has(k))).toEqual([])
  })

  it('has no key with a dot in its own name: vue-i18n reads a dot as a level, so such a text never shows', () => {
    const names = (node: Tree): string[] => Object.entries(node).flatMap(([k, v]) => [k, ...(typeof v === 'string' ? [] : names(v))])
    for (const m of [en, ar]) expect(names(m as Tree).filter((k) => k.includes('.'))).toEqual([])
  })

  it('is there for every key the screens name', () => {
    const used = new Set(sources.flatMap((s) => [...s.matchAll(/(?<![\w.])t\(\s*'([\w-]+(?:\.[\w-]+)+)'/g)].map((m) => m[1]!)))
    expect(used.size).toBeGreaterThan(600)
    // an object ("workspaces.members") is a plural: useCount picks its form
    expect([...used].filter((k) => !words.en.has(k))).toEqual([])
  })

  // "1 workspaces": a text with "one | many" needs the count beside its params, or vue-i18n takes the first form (as in the seller app)
  it('gets the count wherever a text has more than one form', () => {
    const forms = new Set([...words.en, ...words.ar].filter(([, text]) => text.includes(' | ')).map(([k]) => k))
    expect(forms.size).toBeGreaterThan(30)
    const wrong = files.flatMap(([f, source]) => [...source.matchAll(/\bt\((?:[^'(){}]*\?\s*)?'([\w.-]+)'(?:\s*:\s*'([\w.-]+)')?\s*(,\s*\{|\))/g)].filter((m) => {
      if (!forms.has(m[1]!) && !forms.has(m[2] ?? '')) return false
      if (m[3] === ')') return true
      let depth = 1
      let i = m.index + m[0].length
      for (; depth > 0; i++) depth += source[i] === '{' ? 1 : source[i] === '}' ? -1 : 0
      return source[i] !== ','
    }).map((m) => `${m[1]} (${f})`))
    expect(wrong).toEqual([])
  })

  it('has two or four forms in Arabic and two in English, and every one of them compiles', () => {
    for (const [language, counts] of [['en', [2]], ['ar', [2, 4]]] as const) for (const [k, text] of words[language]) {
      const forms = text.split(' | ').length
      if (forms > 1) expect(counts, `${k} (${language})`).toContain(forms)
      expect(() => baseCompile(text, { onError: (e) => { throw e } }), k).not.toThrow()
    }
  })

  it('counts nouns with the number: no "{n} workspaces" for one', () => {
    const plain = [...words.en].filter(([k, text]) => !text.includes(' | ') && !/\.(one|two|few|many|other)$/.test(k) && /^\{(n|w|total)\} (workspaces|errors|events|jobs|invoices|codes|features|subscriptions|migrations|days|changes|clients|members|orders)\b/.test(text)).map(([k]) => k)
    expect(plain).toEqual([])
  })

  it('counts in Arabic as Arabic does', () => {
    expect([0, 1, 2, 3, 10, 11, 100, 103].map((n) => arabicPlural(n, 4))).toEqual([3, 0, 1, 2, 2, 3, 3, 2])
  })

  it('has the words of the feature rules', () => {
    const keys = [
      ...FEATURE_AREAS.flatMap((a) => [`ff.areas.${a.id}`, ...a.features.map((f) => `ff.names.${f}`)]), 'ff.areas.other',
      ...FEATURE_STATES.flatMap((s) => [`ff.where.${s}`, `ff.short.${s}`, `ff.stateHint.${s}`]),
      ...['all', 'none', 'list'].flatMap((c) => [`ff.where.default_${c}`, `ff.stateHint.default_${c}`]),
      ...STAGES.map((s) => `ff.stages.${s}`), ...RULES.map((r) => `ff.rules.${r}`),
      ...SELLER_VIEWS.flatMap((v) => [`ff.views.${v}`, `ff.viewLong.${v}`, `ff.viewCard.${v}`, `ff.viewHint.${v}`]),
    ]
    for (const m of [words.en, words.ar]) expect(keys.filter((k) => !m.get(k))).toEqual([])
  })
})
