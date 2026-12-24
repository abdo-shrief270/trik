import { readdirSync, readFileSync } from 'node:fs'
import { basename, join } from 'node:path'
import { describe, expect, it } from 'vitest'

// A dialog's "Save" sits in the footer and names its form (`form="…"`). With the same id twice in the document the
// browser submits the first one: the button on the other dialog does nothing (adding a workspace on a phone, importing
// product costs). A component that is used in more than one place takes its id from useId().
describe('form ids', () => {
  it('are not fixed in a component that is used more than once', () => {
    const files = ['app', 'layers'].flatMap((root) => (readdirSync(root, { recursive: true }) as string[]).filter((f) => f.endsWith('.vue')).map((f) => join(root, f)))
    const sources = files.map((f) => [f, readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->/g, '')] as const)
    const fixed = sources.filter(([f, s]) => f.includes('/components/') && /<form[^>]*\sid="/.test(s)).map(([f]) => f)
    expect(fixed.length).toBeGreaterThan(0)
    const uses = (name: string) => sources.reduce((n, [, s]) => n + (s.match(new RegExp(`<${name}[\\s/>]`, 'g'))?.length ?? 0), 0)
    expect(fixed.filter((f) => uses(basename(f, '.vue')) > 1)).toEqual([])
  })
})
