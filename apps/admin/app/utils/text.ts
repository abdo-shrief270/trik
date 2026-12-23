/**
 * Names that sellers write, in the boxes where staff confirm something on them. Characters nobody can see (direction
 * overrides, marks, zero-width spaces) could turn the sentence around or make a name impossible to type. The joiners
 * (U+200C, U+200D) stay: names and emoji use them.
 */
const HIDDEN = /[\u200B\u200E\u200F\u061C\u202A-\u202E\u2060-\u2064\u2066-\u2069\uFEFF]/g

/** The text without its invisible direction and spacing characters. */
export function plainText(text: string): string {
  return text.replace(HIDDEN, '')
}

const seen = (text: string) => plainText(text).normalize('NFC').replace(/\s+/g, ' ').trim()

/** Is this the name on screen, as a person can type it? Letters, their case and digits have to match. */
export function sameName(typed: string, name: string): boolean {
  return seen(typed) !== '' && seen(typed) === seen(name)
}
