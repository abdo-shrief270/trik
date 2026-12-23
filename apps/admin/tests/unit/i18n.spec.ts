import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { FEATURE_AREAS, FEATURE_STATES, RULES, SELLER_VIEWS, STAGES } from '../../app/utils/features'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

type Tree = { [k: string]: string | Tree }
const flat = (node: Tree, prefix = ''): [string, string][] => Object.entries(node).flatMap(([k, v]) => (typeof v === 'string' ? [[prefix + k, v] as [string, string]] : flat(v, `${prefix}${k}.`)))
const words = { en: new Map(flat(en as Tree)), ar: new Map(flat(ar as Tree)) }
const app = join(import.meta.dirname, '../../app')
const sources = readdirSync(app, { recursive: true, encoding: 'utf8' }).filter((f) => /\.(vue|ts)$/.test(f) && !f.startsWith('types')).map((f) => readFileSync(join(app, f), 'utf8'))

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
