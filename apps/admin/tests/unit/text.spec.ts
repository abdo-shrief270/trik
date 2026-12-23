import { describe, expect, it } from 'vitest'
import { plainText, sameName } from '../../app/utils/text'

describe('a name a seller wrote, in a confirmation', () => {
  it('cannot turn the sentence around with characters nobody sees', () => {
    expect(plainText('Shop \u202Eevas\u202C \u2067x\u2069\u200B')).toBe('Shop evas x')
    expect(plainText('محل القطن')).toBe('محل القطن')
    expect(plainText('👩‍💻')).toBe('👩‍💻')
  })

  it('can be typed as it is seen, and nothing else passes', () => {
    expect(sameName('Nile  Gadgets ', 'Nile Gadgets')).toBe(true)
    expect(sameName('Nile Gadgets', ' Nile \u200FGadgets\u200B')).toBe(true)
    expect(sameName('nile gadgets', 'Nile Gadgets')).toBe(false)
    expect(sameName('Nile', 'Nile Gadgets')).toBe(false)
    expect(sameName('', '\u202E')).toBe(false)
  })
})
