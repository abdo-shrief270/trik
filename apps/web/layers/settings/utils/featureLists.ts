/**
 * Pure logic of Settings › Features (S30): the features in three lists (on, coming, in a bigger plan). Tested in
 * tests/unit/featuresPage.spec.ts.
 */
import type { FeatureDetail } from '../../../app/utils/features'

export interface FeatureRow extends FeatureDetail { id: string }
export interface FeatureLists { on: FeatureRow[]; soon: FeatureRow[]; locked: { plan: string | null; rows: FeatureRow[] }[] }

/**
 * `names`: the features with a name of their own here; one without is internal and left out. On: the ones that can be
 * hidden come in the API's order, after the new ones. Coming: the nearest date first, then the ones without a date.
 */
export function featureLists(details: Readonly<Record<string, FeatureDetail>>, named: (id: string) => boolean): FeatureLists {
  const rows = Object.entries(details).filter(([id]) => named(id)).map(([id, d]) => ({ ...d, id }))
  const locked = rows.filter((r) => r.view === 'locked')
  return {
    on: rows.filter((r) => r.view === 'on').sort((a, b) => Number(b.canHide) - Number(a.canHide)),
    soon: rows.filter((r) => r.view === 'coming_soon').sort((a, b) => (a.expected ?? '9').localeCompare(b.expected ?? '9')),
    locked: [...new Set(locked.map((r) => r.plan))].map((plan) => ({ plan, rows: locked.filter((r) => r.plan === plan) })),
  }
}
