/**
 * Invisible characters that turn the order of the text after them around. A customer can put them in their name, or in
 * a file's name ("photo<RLO>gpj.exe" reads "photoexe.jpg"), so names other people chose are shown without them.
 */
const TURNS = /[‪-‮⁦-⁩]/g
export const plainName = (text: string | null | undefined): string => (text ?? '').replace(TURNS, '')

/**
 * A name inside a sentence of the other direction ("Merged by كريم · 22 Dec"): wrapped in Unicode isolates, so the
 * words and numbers after it keep their places. For text put into a message; in a template use `<bdi>`.
 */
export const isolate = (text: string | null | undefined): string => {
  const clean = plainName(text)
  return clean ? `⁨${clean}⁩` : ''
}
