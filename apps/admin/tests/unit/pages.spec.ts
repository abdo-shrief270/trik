import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

// A page's useHead title is read at once: a ref it reads must be declared before the call, or the page crashes on
// load ("Cannot access … before initialization"). This took down the workspace page (2026-12).
function pages(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    return statSync(path).isDirectory() ? pages(path) : path.endsWith('.vue') ? [path] : []
  })
}

describe('pages', () => {
  it.each(pages(join(__dirname, '../../app/pages')))('%s reads nothing in useHead before declaring it', (file) => {
    const lines = readFileSync(file, 'utf8').split('\n')
    const declared = new Map<string, number>()
    lines.forEach((line, i) => {
      const m = /^\s*(?:const|let)\s+(\w+)\s*=/.exec(line)
      if (m && !declared.has(m[1]!)) declared.set(m[1]!, i)
    })
    const early: string[] = []
    lines.forEach((line, i) => {
      if (!line.includes('useHead(')) return
      for (const [, name] of line.matchAll(/\b(\w+)\.value\b/g)) {
        if ((declared.get(name!) ?? -1) > i) early.push(`${name} (line ${i + 1})`)
      }
    })
    expect(early).toEqual([])
  })
})
