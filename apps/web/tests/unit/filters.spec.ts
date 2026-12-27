import { describe, expect, it } from 'vitest'
import { appliedFilters, capped, countText, filterOf, pressValue, searchFields, shortcuts, shownOptions, typedFilters, waysOut, type FilterField } from '../../layers/ui/utils/filters'

const fields: FilterField[] = [
  { id: 'channel', title: 'القناة', many: true, options: [{ value: 'whatsapp', label: 'WhatsApp', count: 4 }, { value: 'instagram', label: 'إنستجرام', count: 0 }] },
  { id: 'tag', title: 'Tags', many: false, options: [{ value: 't:1', label: 'مرتجع' }, { value: 't2', label: 'Wholesale' }] },
  { id: 'sort', title: 'Sort', many: false, required: true, options: [{ value: 'newest', label: 'Newest' }, { value: 'oldest', label: 'Oldest' }] },
]

describe('a press on a filter', () => {
  it('adds and takes off where several fit, replaces where one does', () => {
    expect(pressValue(['a'], 'b', { many: true })).toEqual(['a', 'b'])
    expect(pressValue(['a', 'b'], 'a', { many: true })).toEqual(['b'])
    expect(pressValue(['a'], 'b', { many: false })).toEqual(['b'])
    expect(pressValue(['a'], 'a', { many: false })).toEqual([])
  })
  it('never empties a field that always has one, nor passes the most it takes', () => {
    expect(pressValue(['a'], 'a', { many: false, required: true })).toEqual(['a'])
    expect(pressValue(['a', 'b'], 'c', { many: true, max: 2 })).toEqual(['a', 'b'])
    expect(pressValue(['a', 'b'], 'b', { many: true, max: 2 })).toEqual(['a'])
  })
})

describe('chips', () => {
  it('one for each value that is on, and a name for what no option has', () => {
    const on = appliedFilters(fields, { channel: ['whatsapp', 'instagram'], tag: ['gone'], sort: ['newest'] }, (f, v) => `${f}?${v}`)
    expect(on).toEqual([{ id: 'channel:whatsapp', label: 'WhatsApp' }, { id: 'channel:instagram', label: 'إنستجرام' }, { id: 'tag:gone', label: 'tag?gone' }])
    // of a field that always has one, all but the first
    expect(appliedFilters(fields, { sort: ['oldest'] })).toEqual([{ id: 'sort:oldest', label: 'Oldest' }])
  })
  it('an id comes apart again, a colon in the value included', () => {
    expect(filterOf('tag:t:1')).toEqual({ field: 'tag', value: 't:1' })
  })
  it('shortcuts leave out what is on, what isn\'t offered, and another value of a field that takes one', () => {
    const wanted = [['channel', 'whatsapp'], ['channel', 'instagram'], ['tag', 't2'], ['order', 'x']] as const
    expect(shortcuts(fields, {}, wanted)).toEqual([{ id: 'channel:whatsapp', label: 'WhatsApp', count: 4 }, { id: 'channel:instagram', label: 'إنستجرام', count: 0 }, { id: 'tag:t2', label: 'Wholesale' }])
    expect(shortcuts(fields, { channel: ['whatsapp'], tag: ['t:1'] }, wanted).map((s) => s.id)).toEqual(['channel:instagram'])
    // "any" of a field that always has one is no choice yet
    expect(shortcuts(fields, { sort: ['newest'] }, [['sort', 'oldest']])).toHaveLength(1)
    expect(shortcuts(fields, { sort: ['oldest'] }, [['sort', 'newest']])).toEqual([])
  })
})

describe('long lists', () => {
  const many = Array.from({ length: 10 }, (_, i) => ({ value: `${i}`, label: `Tag ${i}` }))
  it('start short, with the chosen ones wherever they are', () => {
    expect(shownOptions(many, ['8'], 3).map((o) => o.value)).toEqual(['0', '1', '2', '8'])
    expect(shownOptions(many.slice(0, 4), [], 3)).toHaveLength(4)
  })
  it('the search finds an option by its words, whatever the Arabic letter forms, or a field by its title', () => {
    expect(searchFields(fields, 'انستجرام').map((f) => [f.id, f.options.length])).toEqual([['channel', 1]])
    expect(searchFields(fields, 'القناه')[0]!.options).toHaveLength(2)
    expect(searchFields(fields, 'zzz')).toEqual([])
    expect(searchFields(fields, ' ')).toHaveLength(3)
  })
})

describe('a filter typed in the search box', () => {
  const offer = (text: string, chosen = {}) => typedFilters(fields, chosen, text).map((o) => [o.field.id, o.option.value, o.rest])
  it('is offered by its first letters, and its word leaves the box', () => {
    expect(offer('منى whats')).toEqual([['channel', 'whatsapp', 'منى']])
    expect(offer('oldest WHOLESALE')).toEqual([['tag', 't2', 'oldest'], ['sort', 'oldest', 'WHOLESALE']])
  })
  it('not from two letters, nor when it is on, nor the first of a field that always has one', () => {
    expect(offer('wh')).toEqual([])
    expect(offer('whatsapp', { channel: ['whatsapp'] })).toEqual([])
    expect(offer('newest')).toEqual([])
    expect(offer('01012345678')).toEqual([])
  })
})

describe('numbers beside filters', () => {
  it('are exact under a thousand, then 999+; a number that is only "at least" says so', () => {
    expect([capped(0), capped(999), capped(1000), capped(41_000, true), capped(120, true)]).toEqual([0, 999, '999+', '999+', '120+'])
    expect(countText(1284, 'ar')).toBe('1,284')
    expect(countText('999+', 'ar')).toBe('\u2066999+\u2069') // left to right among Arabic words
  })
  it('an empty list offers to take off the last three filters, not the only one', () => {
    const on = ['a', 'b', 'c', 'd'].map((id) => ({ id, label: id }))
    expect(waysOut(on).map((a) => a.id)).toEqual(['d', 'c', 'b'])
    expect(waysOut(on.slice(0, 1))).toEqual([])
  })
})
