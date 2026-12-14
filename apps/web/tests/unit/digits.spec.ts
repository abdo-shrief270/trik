import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

/**
 * The brand rule "Western digits in both languages", enforced:
 * 1. no locale string contains an Arabic-Indic (٠-٩) or Persian (۰-۹) digit, or the Arabic percent / decimal signs;
 * 2. no source file names a plain Arabic Intl locale ('ar-EG'): formatters go through layers/ui/utils/format.ts
 *    (`intlLocale()` → 'ar-EG-u-nu-latn'). ESLint has the same rule for scripts; this also covers templates.
 */
const root = join(import.meta.dirname, '../..')
const EASTERN = /[\u0660-\u0669\u06f0-\u06f9\u066a\u066b\u066c]/

function messages(node: unknown, prefix = ''): [string, string][] {
  if (typeof node === 'string') return [[prefix, node]]
  if (node && typeof node === 'object') return Object.entries(node).flatMap(([k, v]) => messages(v, prefix ? `${prefix}.${k}` : k))
  return []
}

function sources(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    if (['node_modules', '.nuxt', '.output', 'dist', 'types'].includes(name)) return []
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return sources(path)
    return /\.(vue|ts|mjs)$/.test(name) ? [path] : []
  })
}

describe('Western digits (brand rule)', () => {
  it.each([['ar', ar], ['en', en]] as const)('no Arabic-Indic digits in the %s locale file', (_lang, locale) => {
    expect(messages(locale).filter(([, text]) => EASTERN.test(text)).map(([key]) => key)).toEqual([])
  })

  it('no plain Arabic Intl locale in the source: use intlLocale()', () => {
    // 'ar-EG' (or any ar-XX) as a whole string literal; 'ar-EG-u-nu-latn' is the allowed one
    const plain = /['"`]ar-[A-Za-z]{2,4}['"`]/
    const offenders = [...sources(join(root, 'app')), ...sources(join(root, 'layers'))]
      .filter((file) => plain.test(readFileSync(file, 'utf8')))
      .map((file) => relative(root, file))
    expect(offenders).toEqual([])
  })
})
