/**
 * Pure logic of UiMultiSelect and the command bar's matching (tested in tests/unit/select.spec.ts).
 * Matching ignores case, Arabic diacritics and letter variants (أ إ آ → ا, ى → ي, ة → ه), and reads digits typed on
 * an Arabic keyboard as Western ones, so "منصوره" finds "المنصورة" and "١٠٤٨" finds "1048".
 */
import { toWesternDigits } from './format'

export function normalizeSearch(text: string): string {
  return toWesternDigits(text)
    .toLowerCase()
    .normalize('NFKD')
    .replace(/[\u0300-\u036f\u064b-\u065f\u0670\u0640]/g, '')
    .replace(/[أإآٱ]/g, 'ا')
    .replace(/ى/g, 'ي')
    .replace(/ة/g, 'ه')
    .replace(/\s+/g, ' ')
    .trim()
}

/** Where `query` matches in `label`: [start, end) in the label's own characters, or null. Empty query: no match. */
export function matchRange(label: string, query: string): [number, number] | null {
  const q = normalizeSearch(query)
  if (!q) return null
  // normalise one character at a time so positions map back to the label
  const chars = [...label]
  const map: number[] = []
  let flat = ''
  chars.forEach((ch, i) => {
    for (const n of normalizeChar(ch)) { flat += n; map.push(i) }
  })
  const at = flat.indexOf(q)
  if (at < 0) return null
  const start = map[at]!
  const end = map[at + q.length - 1]! + 1
  // back to UTF-16 offsets
  const offset = (n: number) => chars.slice(0, n).join('').length
  return [offset(start), offset(end)]
}
function normalizeChar(ch: string): string {
  if (/\s/.test(ch)) return ' '
  return toWesternDigits(ch).toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f\u064b-\u065f\u0670\u0640]/g, '').replace(/[أإآٱ]/g, 'ا').replace(/ى/g, 'ي').replace(/ة/g, 'ه')
}

/** A label cut in three for highlighting the match: before, the match, after. */
export function highlightParts(label: string, query: string): [string, string, string] {
  const r = matchRange(label, query)
  return r ? [label.slice(0, r[0]), label.slice(r[0], r[1]), label.slice(r[1])] : [label, '', '']
}

export interface SelectOption { value: string; label: string; count?: number | null; disabled?: boolean }

/** The options a query keeps: those whose label matches, a match at the start of a word first, then the rest in their own order. */
export function filterOptions<T extends { label: string }>(options: readonly T[], query: string): T[] {
  const q = normalizeSearch(query)
  if (!q) return [...options]
  const scored = options
    .map((o, i) => { const n = normalizeSearch(o.label); const at = n.indexOf(q); return { o, i, at, word: at === 0 || n[at - 1] === ' ' } })
    .filter((x) => x.at >= 0)
  return scored.sort((a, b) => Number(b.word) - Number(a.word) || a.i - b.i).map((x) => x.o)
}

/** What a closed multi-select shows: the first `max` labels and how many more ("Cairo, Giza +1"). */
export function selectedSummary(options: readonly SelectOption[], values: readonly string[], max = 2): { labels: string[]; more: number } {
  const chosen = values.map((v) => options.find((o) => o.value === v)?.label).filter((l): l is string => !!l)
  return { labels: chosen.slice(0, max), more: Math.max(0, chosen.length - max) }
}
