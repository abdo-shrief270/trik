/**
 * Code 128 for the courier label (C6): a real, scannable barcode drawn as plain SVG bars, with no library and no
 * font. Tested in tests/unit/labels.spec.ts against the standard's own check digits; the printed page was read back
 * with a decoder.
 *
 * Digits in pairs use set C (half the width), everything else set B. A value with a character outside printable
 * ASCII cannot be encoded: `code128()` answers null and the label prints the text alone.
 */
const PATTERNS = [
  '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222',
  '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321',
  '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
  '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224',
  '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
  '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
  '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
] as const

const START_B = 104
const START_C = 105
const CODE_B = 100
const CODE_C = 99
const STOP = 106
/** The quiet zone on each side, in modules (the standard asks for at least 10). */
export const QUIET_MODULES = 10

/** The symbol values for a text: start, data (with set switches), check digit, stop. Null when it cannot be encoded. */
export function code128Values(text: string): number[] | null {
  if (!text || text.length > 48 || !/^[\x20-\x7e]+$/.test(text)) return null
  const values: number[] = []
  let set: 'B' | 'C' | null = null
  let i = 0
  const digitsAt = (at: number) => /^\d*/.exec(text.slice(at))![0].length
  while (i < text.length) {
    const run = digitsAt(i)
    if (set === 'C' && run >= 2) {
      values.push(Number(text.slice(i, i + 2)))
      i += 2
      continue
    }
    // set C pays off for 4 digits at the start or the end of the text, 6 in the middle
    if (set !== 'C' && run >= (set === null || i + run === text.length ? 4 : 6)) {
      if (run % 2 === 1) {
        // an odd run: its first digit goes in set B, the pairs after it in set C
        if (set === null) values.push(START_B)
        set = 'B'
        values.push(text.charCodeAt(i) - 32)
        i++
      }
      values.push(set === null ? START_C : CODE_C)
      set = 'C'
      continue
    }
    if (set !== 'B') {
      values.push(set === null ? START_B : CODE_B)
      set = 'B'
    }
    values.push(text.charCodeAt(i) - 32)
    i++
  }
  const check = values.reduce((sum, v, n) => sum + v * Math.max(1, n), 0) % 103
  return [...values, check, STOP]
}

export interface Barcode {
  /** Bars as [x, width] in modules, the quiet zone included in x. */
  bars: [number, number][]
  /** Total width in modules, both quiet zones included. */
  width: number
}

/**
 * The widest symbol a 100 mm label can carry: beyond it a bar is thinner than two dots of a 203 dpi thermal printer
 * and no scanner reads it. About 30 mixed characters, or 60 digits.
 */
export const MAX_MODULES = 390

/** The bars of a Code 128 symbol for `text`, or null when it cannot be encoded, or would be too fine to scan. */
export function code128(text: string): Barcode | null {
  const values = code128Values(text)
  if (!values) return null
  const bars: [number, number][] = []
  let x = QUIET_MODULES
  for (const v of values) {
    const pattern = PATTERNS[v]!
    for (let n = 0; n < pattern.length; n++) {
      const w = Number(pattern[n])
      if (n % 2 === 0) bars.push([x, w])
      x += w
    }
  }
  const width = x + QUIET_MODULES
  return width > MAX_MODULES ? null : { bars, width }
}
