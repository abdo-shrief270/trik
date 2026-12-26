import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import { toWesternDigits } from '../../../web/layers/ui/utils/format'
import { pressRate, reelLink, reelName } from '../../app/utils/reels'

const { names } = JSON.parse(readFileSync(join(import.meta.dirname, '../../../../packages/contracts/site-source-names.json'), 'utf8')) as { names: [string, string | null][] }

describe('a link for a reel', () => {
  beforeAll(() => vi.stubGlobal('toWesternDigits', toWesternDigits))

  it.each(names)('names %j as %j, like the site and the API', (typed, clean) => {
    expect(reelName(typed)).toBe(clean)
  })

  it('takes digits from an Arabic keyboard', () => {
    expect(reelName('reel ٢')).toBe('reel-2')
  })

  it('opens the page in the chosen language', () => {
    expect(reelLink('https://trik.chat', 'reel1', 'ar')).toBe('https://trik.chat/?r=reel1')
    expect(reelLink('https://trik.chat/', 'reel1', 'en')).toBe('https://trik.chat/en?r=reel1')
  })

  it('has no rate without a visit', () => {
    expect(pressRate({ visits: 40, whatsapp: 10 })).toBe(0.25)
    expect(pressRate({ visits: 0, whatsapp: 1 })).toBeNull()
  })
})
