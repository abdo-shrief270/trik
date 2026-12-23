import type { TableColumn } from '../../ui/components/UiTable.vue'

/**
 * Where a column's cell goes in a phone's compact row (SettingsTable): beside the name (`title`, `chip`), in the one line
 * under it (`line`), on a line of its own (`block`), among small labelled numbers (`grid`), under everything (`foot`), at
 * the end of the row (`end`: a switch, a button, a menu), or nowhere (`none`: the row's panel has it).
 */
export type PhonePlace = 'title' | 'chip' | 'line' | 'block' | 'grid' | 'foot' | 'end' | 'none'
export interface SettingsColumn<Row extends object = object> extends TableColumn {
  phone?: PhonePlace
  /** In the line or on its own line: the column's label before the value ("Used 12 of 100"). */
  phoneLabel?: boolean
  /** Nothing to say for this row: the cell is left out instead of printing "—". */
  phoneEmpty?: (row: Row) => boolean
}

/** Its place when the column doesn't say: the primary one is the name, buttons at the end, numbers in the grid, the rest in the line. */
export const phonePlace = (c: Pick<SettingsColumn, 'phone' | 'primary' | 'hideLabel' | 'numeric'>): PhonePlace =>
  c.phone ?? (c.primary ? 'title' : c.hideLabel ? 'end' : c.numeric ? 'grid' : 'line')

/** One row's columns by place, in the table's order, without the ones that have nothing to say. */
export function phoneCells<Row extends object, C extends SettingsColumn<Row>>(columns: readonly C[], row: Row): Record<PhonePlace, C[]> {
  const out: Record<PhonePlace, C[]> = { title: [], chip: [], line: [], block: [], grid: [], foot: [], end: [], none: [] }
  for (const c of columns) if (!c.phoneEmpty?.(row)) out[phonePlace(c)].push(c)
  return out
}
