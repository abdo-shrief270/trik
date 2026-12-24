#!/usr/bin/env node
// Generates tokens.css from tokens.json. Run `node packages/design-tokens/build.mjs` after editing the JSON;
// `--check` exits 1 when tokens.css is stale (apps/web's tests/unit/kit.spec.ts runs it).
//
// Each entry becomes `--trik-<group>-<name>`; extra keys become a suffix (`bg` → `-bg`, `text` → `-text`,
// `line-height` → `-line-height`). `use` is documentation. `dark` is the value in the dark theme: a string replaces
// `value`, an object replaces the keys it names. Light values go in `:root`, dark ones in `[data-theme="dark"]`
// (set on <html> by each app's /theme.js before the first paint; see docs/frontend/ui-foundation.md).
import { readFileSync, writeFileSync } from 'node:fs'

const SKIP = new Set(['use', 'dark'])
const name = (group, token, key) => `--trik-${group}-${token}${key === 'value' ? '' : `-${key}`}`

/** [variable, value] pairs of one theme. */
export function variables(tokens, theme = 'light') {
  const out = []
  for (const [group, entries] of Object.entries(tokens)) {
    for (const [token, entry] of Object.entries(entries)) {
      if (theme === 'light') {
        for (const [key, value] of Object.entries(entry)) if (!SKIP.has(key)) out.push([name(group, token, key), value])
      } else if (entry.dark !== undefined) {
        const dark = typeof entry.dark === 'string' ? { value: entry.dark } : entry.dark
        for (const [key, value] of Object.entries(dark)) if (value !== entry[key]) out.push([name(group, token, key), value])
      }
    }
  }
  return out
}

export function buildCss(tokens) {
  const block = (selector, pairs, extra = []) => [`${selector} {`, ...extra, ...pairs.map(([k, v]) => `  ${k}: ${v};`), '}']
  return [
    '/* Generated from tokens.json. Do not edit by hand. */',
    // [data-theme="light"] too: an element inside a dark page can ask for the light values (a printed invoice's preview)
    ...block(':root, [data-theme="light"]', variables(tokens, 'light'), ['  color-scheme: light;']),
    // Not in print: paper is white, and browsers drop backgrounds, so dark-theme text would print pale on white.
    '@media not print {',
    ...block('[data-theme="dark"]', variables(tokens, 'dark'), ['  color-scheme: dark;']),
    '}',
    '',
  ].join('\n')
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const json = new URL('./tokens.json', import.meta.url)
  const css = new URL('./tokens.css', import.meta.url)
  const out = buildCss(JSON.parse(readFileSync(json, 'utf8')))
  if (process.argv.includes('--check')) {
    if (readFileSync(css, 'utf8') !== out) {
      console.error('tokens.css is stale: run `node packages/design-tokens/build.mjs`')
      process.exit(1)
    }
  } else {
    writeFileSync(css, out)
  }
}
