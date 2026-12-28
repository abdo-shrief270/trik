/** Branches (#291): which branch serves a place. The same rule as the API: the district, else the governorate, else the one that takes the rest. */
import type { components } from '~/types/api'

export type Branch = components['schemas']['Branch']
export type BranchWhy = 'district' | 'region' | 'rest' | 'none' | 'part' | 'partNone'

export function branchFor(branches: readonly Branch[], region: string, district: string): { branch: Branch | null; why: BranchWhy } {
  const byDistrict = district ? branches.find((b) => b.districts.includes(district)) : undefined
  if (byDistrict) return { branch: byDistrict, why: 'district' }
  const byRegion = region ? branches.find((b) => b.regions.includes(region)) : undefined
  if (byRegion) return { branch: byRegion, why: 'region' }
  const rest = branches.find((b) => b.fallback)
  // the whole governorate was asked about, and some of its districts have a branch of their own
  const part = !district && branches.some((b) => b.districts.some((d) => regionOfDistrict(d) === region))
  return rest ? { branch: rest, why: part ? 'part' : 'rest' } : { branch: null, why: part ? 'partNone' : 'none' }
}
export interface BranchForm { name: string; team: string; regions: string[]; districts: string[]; fallback: boolean }
export const branchForm = (b: Branch | null): BranchForm => ({ name: b?.name ?? '', team: b?.team_id ?? '', regions: [...(b?.regions ?? [])], districts: [...(b?.districts ?? [])], fallback: b?.fallback ?? false })
/** What was added to a list and taken out of it since the form opened, on the list as it is now. */
const changed = (list: readonly string[], was: readonly string[], now: readonly string[]) => [...now.filter((x) => list.includes(x) || !was.includes(x)), ...list.filter((x) => !was.includes(x) && !now.includes(x))]
/**
 * What a save sends: only what was changed (`was`: the form as it opened), so what somebody else changed meanwhile stays. The places
 * go as whole lists: the ones a teammate added or took out since then (`now`) are kept as they made them.
 */
export function branchBody(form: BranchForm, was: BranchForm | null, now: BranchForm | null = was) {
  const all = { name: form.name.trim(), team_id: form.team || null, regions: form.regions, districts: form.districts, fallback: form.fallback }
  if (!was) return all
  const before = { name: was.name.trim(), team_id: was.team || null, regions: was.regions, districts: was.districts, fallback: was.fallback }
  const out = Object.fromEntries(Object.entries(all).filter(([k, v]) => JSON.stringify(v) !== JSON.stringify(before[k as keyof typeof before]))) as Partial<typeof all>
  for (const k of ['regions', 'districts'] as const) if (out[k] && now) out[k] = changed(form[k], was[k], now[k])
  return out
}
/** The words for a refused save, or null for the general ones: what the API checks again may have changed since the form opened. */
export function branchErrorKey(problem: { code?: string; errors?: Record<string, string[]> | null }): string | null {
  if (problem.code === 'branch-overlap') return 'branches.errors.overlap'
  if (problem.code === 'too-many-branches') return 'branches.errors.many'
  return problem.errors?.team_id ? 'branches.errors.team' : null
}
/** The governorate a district code belongs to: `GZ.dokki` is in GZ. */
export const regionOfDistrict = (code: string) => code.slice(0, code.indexOf('.'))
/** The branch's districts by governorate, in the order they were chosen. */
export function districtsByRegion(codes: readonly string[]): [region: string, codes: string[]][] {
  const out = new Map<string, string[]>()
  for (const c of codes) out.set(regionOfDistrict(c), [...(out.get(regionOfDistrict(c)) ?? []), c])
  return [...out]
}
/** Where new orders go from the places of a branch that is deleted: the branches that get them, and whether some are left without one. */
export function afterDelete(branches: readonly Branch[], gone: Branch): { names: string[]; open: boolean } {
  const left = branches.filter((b) => b.id !== gone.id)
  const places = [...gone.regions.map((r) => [r, ''] as const), ...gone.districts.map((d) => [regionOfDistrict(d), d] as const)]
  const to = places.map(([region, district]) => branchFor(left, region, district).branch)
  // it took the rest, or serves no place yet: what counts is who takes the rest now
  if (gone.fallback || !places.length) to.push(left.find((b) => b.fallback) ?? null)
  return { names: [...new Set(to.flatMap((b) => (b ? [b.name] : [])))], open: to.includes(null) }
}
/** The governorates no branch serves whole, not even in part. */
export const openRegions = (branches: readonly Branch[], all: readonly string[]) =>
  all.filter((r) => !branches.some((b) => b.regions.includes(r) || b.districts.some((d) => regionOfDistrict(d) === r)))
