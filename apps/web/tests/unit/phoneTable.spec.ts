import { describe, expect, it } from 'vitest'
import { phoneCells, phonePlace, type SettingsColumn } from '../../layers/settings/utils/phoneTable'

describe('a settings list on a phone', () => {
  it('places a column by what it is, unless it says so itself', () => {
    expect(phonePlace({ primary: true })).toBe('title')
    expect(phonePlace({ hideLabel: true })).toBe('end')
    expect(phonePlace({ numeric: true })).toBe('grid')
    expect(phonePlace({})).toBe('line')
    expect(phonePlace({ numeric: true, phone: 'line' })).toBe('line')
  })
  it('groups a row\'s cells in the table\'s order and leaves out the ones with nothing to say', () => {
    const columns: SettingsColumn<{ note: string }>[] = [
      { id: 'name', label: 'Name', primary: true }, { id: 'state', label: 'State', phone: 'chip' }, { id: 'team', label: 'Team' }, { id: 'note', label: 'Note', phoneEmpty: (r) => !r.note }, { id: 'actions', label: 'Actions', hideLabel: true },
    ]
    const ids = (note: string) => Object.fromEntries(Object.entries(phoneCells(columns, { note })).filter(([, list]) => list.length).map(([place, list]) => [place, list.map((c) => c.id)]))
    expect(ids('hi')).toEqual({ title: ['name'], chip: ['state'], line: ['team', 'note'], end: ['actions'] })
    expect(ids('').line).toEqual(['team'])
  })
})
