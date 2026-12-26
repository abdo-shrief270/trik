/**
 * The HQ shell's pure logic: the grouped navigation (what a staff role may see), the phone top bar's title, the
 * readable names of permissions, and the scale of the overview charts. No Vue here, so it is unit-tested.
 */

export type NavIcon = 'home' | 'store' | 'users' | 'chat' | 'trash' | 'activity' | 'flag' | 'calendar' | 'settings' | 'check' | 'flask' | 'card' | 'coin' | 'megaphone' | 'shield' | 'lock' | 'link'

export interface NavItem {
  to: string
  /** i18n key under `nav.*` */
  key: string
  icon: NavIcon
  /** the `platform.*` permission that shows the item; null: every signed-in staff member */
  permission: string | null
  /** Also an icon of the rail (the places staff open most). */
  rail?: boolean
  /** Which number of `useHqCounts()` sits beside it. */
  count?: HqCountKey
}

export type HqCountKey = 'workspaces' | 'desk' | 'alerts' | 'features' | 'releases'

export interface NavGroup {
  /** i18n key under `nav.groups.*` */
  id: 'customers' | 'system' | 'money' | 'company'
  items: NavItem[]
}

/** Every HQ destination, grouped by the job it serves. The order is the order on screen. */
export const NAV: readonly NavGroup[] = [
  {
    id: 'customers',
    items: [
      { to: '/', key: 'overview', icon: 'home', permission: null, rail: true },
      { to: '/workspaces', key: 'workspaces', icon: 'store', permission: 'platform.workspaces.view', rail: true, count: 'workspaces' },
      { to: '/users', key: 'users', icon: 'users', permission: 'platform.users.view' },
      { to: '/desk', key: 'desk', icon: 'chat', permission: 'platform.desk.view', rail: true, count: 'desk' },
      { to: '/deletions', key: 'deletions', icon: 'trash', permission: 'platform.deletions.request' },
    ],
  },
  {
    id: 'system',
    items: [
      { to: '/health', key: 'health', icon: 'activity', permission: 'platform.maintenance.manage', rail: true, count: 'alerts' },
      { to: '/features', key: 'features', icon: 'flag', permission: 'platform.workspaces.view', rail: true, count: 'features' },
      { to: '/releases', key: 'releases', icon: 'calendar', permission: 'platform.workspaces.view', count: 'releases' },
      { to: '/operations', key: 'operations', icon: 'settings', permission: 'platform.maintenance.manage' },
      { to: '/status', key: 'status', icon: 'check', permission: 'platform.maintenance.manage' },
      { to: '/lab', key: 'lab', icon: 'flask', permission: 'platform.lab.run' },
    ],
  },
  {
    id: 'money',
    items: [
      { to: '/plans', key: 'plans', icon: 'card', permission: 'platform.plans.manage', rail: true },
      { to: '/coupons', key: 'coupons', icon: 'coin', permission: 'platform.billing.manage' },
    ],
  },
  {
    id: 'company',
    items: [
      { to: '/announcements', key: 'announcements', icon: 'megaphone', permission: 'platform.maintenance.manage', rail: true },
      { to: '/reels', key: 'reels', icon: 'link', permission: 'platform.workspaces.view' },
      { to: '/staff', key: 'staff', icon: 'shield', permission: 'platform.staff.view', rail: true },
      { to: '/audit', key: 'audit', icon: 'lock', permission: 'platform.audit.view' },
    ],
  },
]

/** The groups a staff member sees: items their permissions allow; a group with nothing left is dropped. */
export function navGroups(can: (permission: string) => boolean): NavGroup[] {
  return NAV.map((g) => ({ id: g.id, items: g.items.filter((i) => i.permission === null || can(i.permission)) })).filter((g) => g.items.length > 0)
}

/** The rail's icons for a staff member: the marked destinations their permissions allow, in the order of the menu. */
export function railItems(can: (permission: string) => boolean): NavItem[] {
  return navGroups(can).flatMap((g) => g.items).filter((i) => i.rail)
}

/**
 * The permission a page needs, or null when every staff member may open it. A detail page belongs to its list; Plans and
 * features sits under Plans but is open to whoever may see workspaces (only an owner changes it), as the API has it.
 */
export function pagePermission(path: string): string | null {
  if (path === '/plans/features') return 'platform.workspaces.view'
  const key = navKeyFor(path)
  return NAV.flatMap((g) => g.items).find((i) => i.key === key)?.permission ?? null
}

/** The `nav.*` key of the page a path belongs to (a detail page belongs to its list). */
export function navKeyFor(path: string): string | null {
  const items = NAV.flatMap((g) => g.items)
  const hit = items.filter((i) => (i.to === '/' ? path === '/' : path === i.to || path.startsWith(`${i.to}/`))).sort((a, b) => b.to.length - a.to.length)[0]
  return hit?.key ?? null
}

/** The areas permissions are listed under in "Show my permissions", in this order; anything else falls in `other`. */
const PERMISSION_AREAS = ['desk', 'workspaces', 'users', 'accounts', 'support', 'notes', 'diagnostics', 'flags', 'limits', 'maintenance', 'lab', 'deletions', 'audit', 'staff', 'billing', 'plans'] as const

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
 * A readable count axis: gridlines a round step apart (1, 2 or 5 × 10ⁿ), at most five steps, and a top that is the
 * first gridline at or above the largest value. 25 → 0, 5, 10, 15, 20, 25; 42 → 0, 10, … 50; 1,234 → 0, 500, 1,000,
 * 1,500. A quiet fortnight (4 or less) keeps 0, 2, 4, so the lines are never fractions.
 */
export function chartScale(max: number): { top: number; ticks: number[] } {
  const m = Number.isFinite(max) && max > 4 ? max : 4
  let step = 2
  if (m > 4) {
    const pow = 10 ** Math.floor(Math.log10(m / 5))
    step = Math.max(1, [1, 2, 5, 10].map((s) => s * pow).find((s) => Math.ceil(m / s) <= 5) ?? 10 * pow)
  }
  const steps = Math.max(2, Math.ceil(m / step))
  return { top: steps * step, ticks: Array.from({ length: steps + 1 }, (_, i) => i * step) }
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
