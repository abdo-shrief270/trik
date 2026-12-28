import type { components } from '~/types/api'

/**
 * Saved views of a list (the inbox, orders, the confirmation board): yours, and those the team shares. Pure; tested in
 * tests/unit/views.spec.ts. Reading and writing them is `useListViews()`, the screens are SavedViews and ViewsDialog.
 */
export type ViewList = 'inbox' | 'orders' | 'board'
type InboxView = components['schemas']['InboxView']
type OrderView = components['schemas']['OrderView']
export type ListView = Omit<InboxView, 'filters' | 'sort'> & { filters: InboxView['filters'] | OrderView['filters']; sort?: InboxView['sort'] }

/** The most views one person keeps for one list. */
export const VIEWS_MAX = 20
export const VIEW_NAME_MAX = 60
/** A name as teammates read it in their menu: one line, without what a paste brings along unseen (control characters, marks that turn the text). The API refuses those. */
// eslint-disable-next-line no-control-regex
export const plainViewName = (name: string): string => name.replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g, ' ').replace(/\s+/g, ' ').trim()

/** Yours by name, then the team's by name: the API's own order, for a view that was just saved or renamed here. */
export const inViewOrder = <V extends Pick<ListView, 'name' | 'mine'>>(views: readonly V[]): V[] => [...views].sort((a, b) => Number(b.mine) - Number(a.mine) || a.name.localeCompare(b.name))

/** Two sets of a list's filters ask for the same rows: whatever the order of the keys, or of the values in a comma list. */
export function sameFilters(a: object, b: object): boolean {
  const plain = (v: unknown) => (typeof v === 'string' && v.includes(',') ? v.split(',').sort().join(',') : v)
  const norm = (f: object) => JSON.stringify(Object.entries(f).filter(([, v]) => v !== undefined && v !== null && v !== false && v !== '').map(([k, v]) => [k, plain(v)] as const).sort(([x], [y]) => x.localeCompare(y)))
  return norm(a) === norm(b)
}

/** The saved view a list shows now: the one that was opened, while it still fits, else the first that does. */
export const viewOnScreen = <V extends { id: string }>(views: readonly V[], fits: (v: V) => boolean, opened?: string | null): V | null => {
  const all = views.filter(fits)
  return all.find((v) => v.id === opened) ?? all[0] ?? null
}

const KNOWN = ['view-exists', 'too-many-views', 'too-many-shared-views', 'search-not-shareable', 'not-your-view'] as const
/** The words for a refused change of a view (`views.errors.*`), or null for the general ones. */
export function viewErrorKey(problem: { status: number; code?: string | null; errors?: Record<string, string[]> }): string | null {
  const known = KNOWN.find((c) => c === problem.code)
  if (known) return `views.errors.${known}`
  if (problem.status === 422 && problem.errors?.name) return 'views.errors.name'
  return problem.status === 404 ? 'views.errors.gone' : problem.status === 422 ? 'views.errors.invalid' : null
}
/** After these the list of views here is old: a teammate deleted or changed it. */
export const staleViews = (problem: { status: number; code?: string | null }): boolean => problem.status === 404 || problem.code === 'not-your-view'
