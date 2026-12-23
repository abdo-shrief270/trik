/**
 * What to look for when an address leads nowhere: the last part of it when it reads like an order number or a word
 * ("/orders/10480" → "10480"), never an id nobody types (a uuid, a long token). Shown in the search box of the page.
 */
export function guessFromPath(path: string): string {
  let last = path.split(/[?#]/)[0]!.split('/').filter(Boolean).pop() ?? ''
  try { last = decodeURIComponent(last) } catch { return '' }
  last = last.replace(/^#/, '')
  return /^\d{2,12}$/.test(last) ? last : ''
}
