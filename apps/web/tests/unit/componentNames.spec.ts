import { existsSync, readdirSync } from 'node:fs'
import { basename, join } from 'node:path'
import { expect, it } from 'vitest'

// Nuxt finds components by file name: with two of the same name one silently takes the other's place on every page.
it('has one component per name', () => {
  const names = ['app/components', ...readdirSync('layers').map((l) => join('layers', l, 'components'))].filter((d) => existsSync(d))
    .flatMap((d) => (readdirSync(d, { recursive: true }) as string[]).filter((f) => f.endsWith('.vue')).map((f) => basename(f)))
  expect(names.filter((n, i) => names.indexOf(n) !== i)).toEqual([])
})
