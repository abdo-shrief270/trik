#!/usr/bin/env node
// Generates tokens.css from tokens.json. Run `node packages/design-tokens/build.mjs` after editing the JSON;
// `--check` exits 1 when tokens.css is stale (apps/web's tests/unit/kit.spec.ts runs it).
//
// Each entry becomes `--trik-<group>-<name>`; extra keys become a suffix (`bg` → `-bg`, `line-height` →
// `-line-height`). `use` is documentation. `dark` is the reserved slot for a future dark theme: it is not emitted
// yet, on purpose (there is no dark theme; see docs/frontend/ui-kit.md).
import { readFileSync, writeFileSync } from 'node:fs'

const SKIP = new Set(['use', 'dark'])

export function buildCss(tokens) {
  const lines = ['/* Generated from tokens.json. Do not edit by hand. */', ':root {']
  for (const [group, entries] of Object.entries(tokens)) {
    for (const [name, entry] of Object.entries(entries)) {
      for (const [key, value] of Object.entries(entry)) {
        if (SKIP.has(key)) continue
        lines.push(`  --trik-${group}-${name}${key === 'value' ? '' : `-${key}`}: ${value};`)
      }
    }
  }
  lines.push('}', '')
  return lines.join('\n')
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
