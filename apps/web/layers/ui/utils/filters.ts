/**
 * The filters of a list, one shape for every screen (UiFilterGroup, UiFilterSide, UiFilterSheet, UiFilterBar): what can
 * be chosen (`FilterField`), what is chosen (`Chosen`), and what a press does. Pure; tested in tests/unit/filters.spec.ts.
 *
 * Fields add up (AND); several values of one field are alternatives (OR). A field that takes one value (`many: false`)
 * is drawn with a round mark: another value replaces the first, and a press on the chosen one takes it off.
 */
import { formatNumber } from './format'

export interface FilterOption {
  value: string
  label: string
  /** How many rows it would leave; null or undefined shows nothing. A text is shown as it is ("999+", see `capped()`). */
  count?: number | string | null
  /** `danger`: the count is a red chip (high risk). */
  tone?: 'danger'
  /** A colour class before the words, never instead of them. */
  dot?: string
  /** A part of the option above it (a number under WhatsApp): drawn a step in. */
  sub?: boolean
}
export interface FilterField {
  id: string
  title: string
  /** Square marks, several at once; else round marks, one at a time. */
  many: boolean
  /** One value is always on, the first when nothing is chosen ("Newest", "Everyone"). It can't be pressed off, and the first one is no filter: no chip. */
  required?: boolean
  options: FilterOption[]
  /** A line under the options. */
  hint?: string
  /** The most values it takes at once. */
  max?: number
  /** How many options show before "Show all" (6 in a panel, 8 in a sheet). */
  limit?: number
  /** What the button that shows them all says ("All governorates (27)"); "Show all (27)" without it. */
  more?: string
}
/** The chosen values of each field, by the field's id. */
export type Chosen = Readonly<Record<string, readonly string[]>>
export interface AppliedFilter { id: string; label: string }
/** The chosen values that narrow: all but the first of a field that always has one. */
const narrowing = (f: FilterField, chosen: Chosen): string[] => (chosen[f.id] ?? []).filter((v) => !f.required || v !== f.options[0]?.value)

/** The values after one is pressed: on or off, replacing the one before in a field that takes one. */
export function pressValue(values: readonly string[], value: string, field: Pick<FilterField, 'many' | 'required' | 'max'>): string[] {
  if (values.includes(value)) return field.required ? [...values] : values.filter((v) => v !== value)
  if (!field.many) return [value]
  return field.max && values.length >= field.max ? [...values] : [...values, value]
}

/** A chip's id for one chosen value (`channel:whatsapp`), and back. */
export const filterId = (field: string, value: string): string => `${field}:${value}`
export function filterOf(id: string): { field: string; value: string } {
  const at = id.indexOf(':')
  return at < 0 ? { field: id, value: '' } : { field: id.slice(0, at), value: id.slice(at + 1) }
}

/** What is on as chips, one for each value, in the fields' order. `name` names a value no option has (a deleted tag, an old link). */
export function appliedFilters(fields: readonly FilterField[], chosen: Chosen, name: (field: string, value: string) => string = (_, v) => v): AppliedFilter[] {
  return fields.flatMap((f) => narrowing(f, chosen).map((v) => ({ id: filterId(f.id, v), label: f.options.find((o) => o.value === v)?.label ?? name(f.id, v) })))
}

/** The daily shortcuts that still make sense: not the ones that are on, nor another value of a field that takes one and has it. */
export function shortcuts(fields: readonly FilterField[], chosen: Chosen, wanted: readonly (readonly [field: string, value: string])[]): (AppliedFilter & { count?: number | string })[] {
  return wanted.flatMap(([id, value]) => {
    const field = fields.find((f) => f.id === id)
    const option = field?.options.find((o) => o.value === value)
    if (!field || !option || chosen[id]?.includes(value) || (!field.many && narrowing(field, chosen).length)) return []
    return [{ id: filterId(id, value), label: option.label, ...(option.count === null || option.count === undefined ? {} : { count: option.count }) }]
  })
}

/** What comes back when one of them is taken off: how many rows, and that in words. */
export interface WayOut { n: number; words: string }
/** Which of the filters that are on an empty list offers to take off: the last ones (the least used fields), three at most. */
export const waysOut = (applied: readonly AppliedFilter[]): AppliedFilter[] => (applied.length > 1 ? applied.slice(-3).reverse() : [])

/** A number the API gives exactly but a screen caps: "999+" from 1,000; `more`: it is "at least" so many ("120+"). */
export const CAP = 1000
export const capped = (n: number, more = false): number | string => (n >= CAP ? `${CAP - 1}+` : more ? `${n}+` : n)
/** A count as it is written beside its filter: a number in Western digits, a text as it is, left to right in both languages. */
export const countText = (count: number | string, locale: string): string => (typeof count === 'number' ? formatNumber(count, locale) : `\u2066${count}\u2069`)

/** The options to show in a long field: the first `limit`, and the chosen ones wherever they are. One more than the limit is shown too: a button would take its place. */
export function shownOptions(options: readonly FilterOption[], chosen: readonly string[], limit: number): FilterOption[] {
  return options.length <= limit + 1 ? [...options] : options.filter((o, i) => i < limit || chosen.includes(o.value))
}

/** Words without case, accents, Arabic vowels and letter forms (أ إ آ, ى, ة). */
const bare = (text: string) => text.toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f\u064b-\u065f\u0670]/g, '').replace(/ى/g, 'ي').replace(/ة/g, 'ه').trim()
/** The fields with the options a search in the filters leaves: by an option's words, or all of a field by its title. */
export function searchFields(fields: readonly FilterField[], text: string): FilterField[] {
  const q = bare(text)
  if (!q) return [...fields]
  return fields.map((f) => (bare(f.title).includes(q) ? f : { ...f, options: f.options.filter((o) => bare(o.label).includes(q)) })).filter((f) => f.options.length)
}

/**
 * The values whose words are typed in a list's search box, to offer them as filters: a typed word of 3 letters or more that
 * starts one of the option's words. `rest`: what stays in the box without the words that were the filter.
 */
export function typedFilters(fields: readonly FilterField[], chosen: Chosen, text: string, max = 3): { field: FilterField; option: FilterOption; rest: string }[] {
  const typed = text.trim().split(/\s+/).filter(Boolean)
  const starts = (label: string, word: string) => [...word].length >= 3 && bare(label).split(/[\s()+]+/).some((w) => w.startsWith(word))
  return fields.flatMap((field) => field.options
    .filter((o, i) => !(field.required && i === 0) && !chosen[field.id]?.includes(o.value) && typed.some((w) => starts(o.label, bare(w))))
    .map((option) => ({ field, option, rest: typed.filter((w) => !starts(option.label, bare(w))).join(' ') }))).slice(0, max)
}
