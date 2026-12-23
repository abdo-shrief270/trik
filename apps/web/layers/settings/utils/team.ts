/**
 * Team settings logic, kept out of the page so it can be tested. The API enforces every rule again
 * (Modules\Workspaces\Application\Invitations, ChangeMemberRole); this only avoids offering what it would refuse.
 */
export type RoleName = 'owner' | 'admin' | 'supervisor' | 'agent' | 'confirmation_agent' | 'marketer' | 'read_only' | 'custom'

/** A role as GET /workspace/roles gives it: built-in ones carry `label` and `descriptions` in both languages (#83). */
export interface ApiRole {
  id?: string
  name?: string
  description?: string | null
  permissions?: string[]
  built_in?: boolean
  label?: { ar: string; en: string } | null
  descriptions?: { ar: string; en: string } | null
}

export interface RoleChoice {
  /** "owner" | "admin" | … | "custom:<uuid>" */
  value: string
  role: RoleName
  customRoleId: string | null
  label: string
  /** One line on what the role is for (built-in: from the API, in the reader's language; custom: what the team wrote). */
  description: string
  /** The role's grants, for the "what can this role do?" summary. */
  permissions: string[]
}

/** Who is choosing: their built-in role and what they may do (GET /workspace/permissions). */
export interface Chooser {
  role: RoleName | undefined
  can: (permission: string) => boolean
}

const text = (t: { ar: string; en: string } | null | undefined, locale: string) => (t ? (locale === 'ar' ? t.ar || t.en : t.en || t.ar) : '')

/** A role's name in the reader's language: the API's label, else the app's own word for it, else its stored name. */
export function roleLabel(role: ApiRole, locale: string, fallback: (role: string) => string | null): string {
  return text(role.label, locale) || (role.built_in && role.id ? fallback(role.id) : null) || role.name || role.id || ''
}

export function roleDescription(role: ApiRole, locale: string): string {
  return text(role.descriptions, locale) || role.description || ''
}

/**
 * May this person give a built-in role? The API's two rules: only an owner makes an owner, and nobody gives more
 * than they have (the grant ceiling). A role with a wildcard grant ("everything", "all of billing") is within reach
 * of owners and admins only; otherwise every permission of the role must be one of the chooser's own.
 */
export function withinCeiling(role: ApiRole, me: Chooser): boolean {
  if (role.id === 'owner') return me.role === 'owner'
  const top = me.role === 'owner' || me.role === 'admin'
  return (role.permissions ?? []).every((g) => g.startsWith('!') || (g.includes('*') ? top : top || me.can(g)))
}

/**
 * The roles someone may offer or give, in the API's order (built-in first, then the workspace's own). Custom roles
 * are all listed (the API checks their permissions against the chooser's).
 */
export function roleChoices(roles: readonly ApiRole[], me: Chooser, locale: string, fallback: (role: string) => string | null = () => null): RoleChoice[] {
  return roles.flatMap((r): RoleChoice[] => {
    if (!r.id) return []
    if (r.built_in && (r.id === 'custom' || !withinCeiling(r, me))) return []
    return [{
      value: r.built_in ? r.id : `custom:${r.id}`,
      role: r.built_in ? (r.id as RoleName) : 'custom',
      customRoleId: r.built_in ? null : r.id,
      label: roleLabel(r, locale, fallback),
      description: roleDescription(r, locale),
      permissions: r.permissions ?? [],
    }]
  })
}

/** The areas of the product a permission belongs to (its first part), in the order the summary lists them. */
export const PERMISSION_AREAS = ['inbox', 'orders', 'confirmation', 'couriers', 'campaigns', 'contacts', 'analytics', 'whatsapp', 'channels', 'automations', 'ai', 'commerce', 'selling', 'payments', 'profit', 'message_costs', 'risk', 'compliance', 'team', 'workspace', 'developer', 'billing'] as const

export interface PermissionSummary {
  /** The role has everything ("*"), minus `except`. */
  everything: boolean
  /** What "everything" leaves out: permissions ("workspace.workspace.delete") or whole areas ("billing.*"). */
  except: string[]
  /** Otherwise: the permissions by area, known areas first. A whole area is one entry, "<area>.*". */
  areas: { area: string; permissions: string[] }[]
}

/**
 * What a role can do, grouped by area, from its grants as GET /workspace/roles returns them ("*", "!billing.*",
 * "orders.orders.view"…). Built for the "what can this role do?" help.
 */
export function permissionSummary(grants: readonly string[]): PermissionSummary {
  const except = grants.filter((g) => g.startsWith('!')).map((g) => g.slice(1))
  if (grants.includes('*')) return { everything: true, except, areas: [] }
  const byArea = new Map<string, string[]>()
  for (const g of grants) {
    if (g.startsWith('!')) continue
    const area = g.split('.')[0] ?? g
    byArea.set(area, [...(byArea.get(area) ?? []), g])
  }
  const order = (a: string) => { const i = (PERMISSION_AREAS as readonly string[]).indexOf(a); return i < 0 ? PERMISSION_AREAS.length : i }
  const areas = [...byArea.entries()].sort((a, b) => order(a[0]) - order(b[0]) || a[0].localeCompare(b[0])).map(([area, permissions]) => ({ area, permissions }))
  return { everything: false, except, areas }
}

/** The choice for a member's or invitation's current role. */
export function choiceValue(role: RoleName, customRoleId: string | null | undefined): string {
  return role === 'custom' && customRoleId ? `custom:${customRoleId}` : role
}

/** Splits a choice back into what the API takes. */
export function parseChoice(value: string): { role: RoleName; custom_role_id: string | null } {
  if (value.startsWith('custom:')) return { role: 'custom', custom_role_id: value.slice('custom:'.length) }
  return { role: value as RoleName, custom_role_id: null }
}

export type InvitationStatus = 'pending' | 'expired' | 'accepted' | 'revoked'

export function statusTone(status: InvitationStatus): 'neutral' | 'warning' | 'success' | 'danger' {
  return ({ pending: 'neutral', expired: 'warning', accepted: 'success', revoked: 'danger' } as const)[status]
}

/** A WhatsApp share link with the invitation (no number: the inviter picks the chat). */
export function whatsappShare(text: string, url: string): string {
  return `https://wa.me/?text=${encodeURIComponent(`${text}\n${url}`)}`
}

/** Can I change or remove this member? Mirrors the API: not myself (except leaving), owners only by owners. */
export function canManageMember(
  me: { id: string; role: RoleName | undefined; canManage: boolean },
  member: { user_id: string; role: RoleName },
): boolean {
  if (!me.canManage || member.user_id === me.id) return false
  return member.role !== 'owner' || me.role === 'owner'
}

/** One permission of the catalogue (GET /workspace/permissions/catalog). */
export interface CatalogPermission { key: string; description: string }

/** Does a list of grants ("*", "orders.*", "!billing.*", "orders.orders.view") include this permission? */
export function grantsInclude(grants: readonly string[], key: string): boolean {
  const match = (g: string) => g === '*' || g === key || (g.endsWith('.*') && key.startsWith(g.slice(0, -1)))
  return !grants.some((g) => g.startsWith('!') && match(g.slice(1))) && grants.some((g) => !g.startsWith('!') && match(g))
}

/** The catalogue by area (the first part of the key), in the order the app lists areas. */
export function catalogAreas(catalog: readonly { permissions?: readonly { key?: string; description?: string }[] }[]): { area: string; permissions: CatalogPermission[] }[] {
  const by = new Map<string, CatalogPermission[]>()
  for (const p of catalog.flatMap((m) => m.permissions ?? [])) {
    if (!p.key) continue
    const area = p.key.split('.')[0]!
    by.set(area, [...(by.get(area) ?? []), { key: p.key, description: p.description ?? '' }])
  }
  const order = (a: string) => { const i = (PERMISSION_AREAS as readonly string[]).indexOf(a); return i < 0 ? PERMISSION_AREAS.length : i }
  return [...by.entries()].sort((a, b) => order(a[0]) - order(b[0])).map(([area, permissions]) => ({ area, permissions }))
}

/** How many members have each role, keyed like `choiceValue`. */
export function peopleByRole(members: readonly { role: RoleName; custom_role: { id: string } | null }[]): Record<string, number> {
  const out: Record<string, number> = {}
  for (const m of members) { const k = choiceValue(m.role, m.custom_role?.id); out[k] = (out[k] ?? 0) + 1 }
  return out
}

/** Only an owner has these: the API refuses them in a custom role (ManageRoles::FORBIDDEN_GRANTS), whoever makes it. */
export const OWNER_ONLY: readonly string[] = ['workspace.workspace.delete', 'billing.subscription.manage', 'billing.exports.create']
