import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { deviceDarkCss } from '../../modules/theme'
import { allow3D } from '../../app/utils/allow3d'
import { refusalCost, refusalSplit } from '../../app/utils/refusal'

const tokens = readFileSync(new URL('../../../../packages/design-tokens/tokens.css', import.meta.url), 'utf8')

describe('the dark theme that follows the device', () => {
  it('carries every dark token over, for screens only', () => {
    const css = deviceDarkCss(tokens)
    const dark = tokens.slice(tokens.indexOf('{', tokens.indexOf('[data-theme="dark"]')) + 1)
    const names = (s: string) => s.slice(0, s.indexOf('}')).match(/--trik-[\w-]+(?=:)/g) ?? []
    expect(css).toContain('@media screen and (prefers-color-scheme: dark)')
    expect(css).toContain('color-scheme: dark')
    expect(names(dark).length).toBeGreaterThan(20)
    expect(css.match(/--trik-[\w-]+(?=:)/g)).toEqual(names(dark))
  })
  it('fails the build when the tokens change shape', () => {
    expect(() => deviceDarkCss(':root {}')).toThrow(/dark/)
    expect(() => deviceDarkCss('[data-theme="dark"] { color: red }')).toThrow(/token list/)
  })
})

describe('the 3D mark', () => {
  const ok = { reduced: false, saveData: false, webgl: true, deviceMemory: 8, cores: 8, size: 164 }
  it('stays flat for reduced motion, Save-Data, no WebGL, a small device and a phone held sideways', () => {
    expect(allow3D(ok)).toBe(true)
    for (const no of [{ reduced: true }, { saveData: true }, { webgl: false }, { deviceMemory: 1 }, { shortSide: 390 }]) expect(allow3D({ ...ok, ...no })).toBe(false)
  })
})

describe('the split of the loss', () => {
  it('adds up to 100, and is 0 and 0 when nothing is lost', () => {
    const split = refusalSplit(refusalCost({ orders: 1000, rate: 25, ship: 60, ad: 40 }))
    expect(split).toEqual({ shipping: 75, ads: 25 })
    expect(refusalSplit(refusalCost({ orders: 1000, rate: 0, ship: 60, ad: 40 }))).toEqual({ shipping: 0, ads: 0 })
  })
})
