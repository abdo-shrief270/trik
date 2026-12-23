/** Pure logic of the organisation page (S6), tested in tests/unit/organisation.spec.ts. */

export const ORG_ROLES = ['owner', 'admin', 'billing', 'member'] as const
export type OrgRole = (typeof ORG_ROLES)[number]

/** One brand's row: the workspace, its billing and its results, whichever of them this person may see. */
export interface BrandRow<B, R> { id: string; name: string; role: string | null; billing: B | null; report: R | null }

export function brandRows<B extends { workspace: { id: string; name: string | null } }, R extends { workspace_id?: string; name?: string }>(
  mine: readonly { id?: string; name?: string; role?: string | null }[], billing: readonly B[], reports: readonly R[],
): BrandRow<B, R>[] {
  const rows = new Map<string, BrandRow<B, R>>()
  const row = (id: string, name: string) => rows.get(id) ?? rows.set(id, { id, name, role: null, billing: null, report: null }).get(id)!
  for (const w of mine) if (w.id) row(w.id, w.name ?? '').role = w.role ?? null
  for (const b of billing) row(b.workspace.id, b.workspace.name ?? '').billing = b
  for (const r of reports) if (r.workspace_id) row(r.workspace_id, r.name ?? '').report = r
  return [...rows.values()]
}

/** What the brands owe together, per currency (never added across currencies). */
export function dueTotals(billing: readonly { amount_due: number; currency: string; amounts_due?: Record<string, number> }[]): { amount: number; currency: string }[] {
  const by: Record<string, number> = {}
  for (const b of billing) for (const [c, n] of Object.entries(b.amounts_due && Object.keys(b.amounts_due).length ? b.amounts_due : { [b.currency]: b.amount_due })) by[c] = (by[c] ?? 0) + n
  return Object.entries(by).map(([currency, amount]) => ({ currency, amount }))
}

/** May this person change that one's organisation role? Not their own; an owner only by an owner. */
export const mayManageOrgMember = (me: { id?: string; role?: string | null }, member: { user_id?: string; role?: string }): boolean =>
  !!member.user_id && member.user_id !== me.id && (member.role !== 'owner' || me.role === 'owner')

/** Our own words for a refused transfer; null for anything else. */
const TRANSFER_CODES = ['workspace-limit', 'transfer-open', 'transfer-closed', 'transfer-expired', 'transfer-stale', 'transfer-cross-shard', 'workspace-suspended', 'workspace-deletion-pending', 'transfer-not-found', 'organization-not-found']
export const transferErrorKey = (code: string | undefined): string | null => (code && TRANSFER_CODES.includes(code) ? `settingsUi.org.transferErrors.${code}` : null)

export const isUuid = (v: string): boolean => /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(v.trim())
