/**
 * The HQ shell's pure logic: the grouped navigation (what a staff role may see), the phone top bar's title, the
 * readable names of permissions, and the scale of the overview charts. No Vue here, so it is unit-tested.
 */

export type NavIcon = 'home' | 'inbox' | 'building' | 'user' | 'results' | 'settings' | 'globe' | 'bell' | 'devices' | 'trash' | 'book' | 'eye'

export interface NavItem {
  to: string
  /** i18n key under `nav.*` */
  key: string
  icon: NavIcon
  /** the `platform.*` permission that shows the item; null: every signed-in staff member */
  permission: string | null
}

export interface NavGroup {
  /** i18n key under `nav.groups.*` */
  id: 'support' | 'platform' | 'governance'
  items: NavItem[]
}

/** Every HQ destination, grouped by the job it serves. The order is the order on screen. */
export const NAV: readonly NavGroup[] = [
  {
    id: 'support',
    items: [
      { to: '/', key: 'overview', icon: 'home', permission: null },
      { to: '/desk', key: 'desk', icon: 'inbox', permission: 'platform.desk.view' },
      { to: '/workspaces', key: 'workspaces', icon: 'building', permission: 'platform.workspaces.view' },
      { to: '/users', key: 'users', icon: 'user', permission: 'platform.users.view' },
    ],
  },
  {
    id: 'platform',
    items: [
      { to: '/health', key: 'health', icon: 'results', permission: 'platform.maintenance.manage' },
      { to: '/operations', key: 'operations', icon: 'settings', permission: 'platform.maintenance.manage' },
      { to: '/status', key: 'status', icon: 'globe', permission: 'platform.maintenance.manage' },
      { to: '/announcements', key: 'announcements', icon: 'bell', permission: 'platform.maintenance.manage' },
      { to: '/lab', key: 'lab', icon: 'devices', permission: 'platform.lab.run' },
    ],
  },
  {
    id: 'governance',
    items: [
      { to: '/deletions', key: 'deletions', icon: 'trash', permission: 'platform.deletions.request' },
      { to: '/audit', key: 'audit', icon: 'book', permission: 'platform.audit.view' },
      { to: '/staff', key: 'staff', icon: 'eye', permission: 'platform.staff.view' },
    ],
  },
]

/** The groups a staff member sees: items their permissions allow; a group with nothing left is dropped. */
export function navGroups(can: (permission: string) => boolean): NavGroup[] {
  return NAV.map((g) => ({ id: g.id, items: g.items.filter((i) => i.permission === null || can(i.permission)) })).filter((g) => g.items.length > 0)
}

/** The `nav.*` key of the page a path belongs to (a detail page belongs to its list), for the phone top bar. */
export function navKeyFor(path: string): string | null {
  const items = NAV.flatMap((g) => g.items)
  const hit = items.filter((i) => (i.to === '/' ? path === '/' : path === i.to || path.startsWith(`${i.to}/`))).sort((a, b) => b.to.length - a.to.length)[0]
  return hit?.key ?? null
}

/** The areas permissions are listed under in "Show my permissions", in this order; anything else falls in `other`. */
const PERMISSION_AREAS = ['desk', 'workspaces', 'users', 'accounts', 'support', 'notes', 'diagnostics', 'flags', 'limits', 'maintenance', 'lab', 'deletions', 'audit', 'staff', 'billing'] as const

export interface PermissionLine {
  slug: string
  /** i18n key under `shell.permissions.*` ("desk.view"); the caller falls back to the slug when the key is missing */
  key: string
}

/**
 * "platform.desk.view" → { area: 'desk', lines: [{ key: 'desk.view' }] }: a staff member's permissions grouped by
 * area in a fixed order, so the list reads the same for every role. Unknown slugs are kept (under `other`), never
 * hidden: what the API grants is what the screen shows.
 */
export function permissionGroups(permissions: readonly string[] | null | undefined): { area: string; lines: PermissionLine[] }[] {
  const groups = new Map<string, PermissionLine[]>()
  for (const slug of [...(permissions ?? [])].sort()) {
    const parts = slug.split('.')
    const known = parts[0] === 'platform' && parts.length === 3 && (PERMISSION_AREAS as readonly string[]).includes(parts[1]!)
    const area = known ? parts[1]! : 'other'
    const line = { slug, key: known ? `${parts[1]}.${parts[2]}` : '' }
    groups.set(area, [...(groups.get(area) ?? []), line])
  }
  const order = [...PERMISSION_AREAS, 'other'] as readonly string[]
  return [...groups.entries()].sort((a, b) => order.indexOf(a[0]) - order.indexOf(b[0])).map(([area, lines]) => ({ area, lines }))
}

/**
 * A readable top for a count axis: the next 1, 2, 2.5, 5 or 10 × 10ⁿ at or above the largest value (never below 4,
 * so the gridlines of a quiet fortnight are whole numbers), and the three gridlines drawn: 0, half, top.
 */
export function chartScale(max: number): { top: number; ticks: [number, number, number] } {
  const m = Number.isFinite(max) && max > 0 ? max : 0
  let top = 4
  if (m > 4) {
    const pow = 10 ** Math.floor(Math.log10(m))
    top = [1, 2, 2.5, 5, 10].map((s) => s * pow).find((s) => s >= m) ?? 10 * pow
    if (top % 2) top += 1 // half of the top is a whole number
  }
  return { top, ticks: [0, top / 2, top] }
}

/** A UiTable column as HQ pages declare it (the kit's `TableColumn`, which a page can't import by name). */
export interface HqColumn {
  id: string
  label: string
  numeric?: boolean
  align?: 'start' | 'end' | 'center'
  hideLabel?: boolean
  primary?: boolean
  stackHidden?: boolean
  class?: string
}
