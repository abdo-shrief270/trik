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
/** The governorate a district code belongs to: `GZ.dokki` is in GZ. */
export const regionOfDistrict = (code: string) => code.slice(0, code.indexOf('.'))
/** The branch's districts by governorate, in the order they were chosen. */
export function districtsByRegion(codes: readonly string[]): [region: string, codes: string[]][] {
  const out = new Map<string, string[]>()
  for (const c of codes) out.set(regionOfDistrict(c), [...(out.get(regionOfDistrict(c)) ?? []), c])
  return [...out]
}
/** The governorates no branch serves whole, not even in part. */
export const openRegions = (branches: readonly Branch[], all: readonly string[]) =>
  all.filter((r) => !branches.some((b) => b.regions.includes(r) || b.districts.some((d) => regionOfDistrict(d) === r)))
