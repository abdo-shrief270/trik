/**
 * What a feature looks like to a seller (M9): pure logic behind useFeatures(), tested in tests/unit/features.spec.ts.
 *
 * `GET /workspace/features` answers `{ features: { inbox: true, campaigns: false, … }, items: [ … ] }`. Each item has
 * the feature's view (`on`, `locked`, `coming_soon`), the plan that includes it, since when it is new, and whether this
 * person has seen it. A hidden feature is absent from the items: a feature that is off and has no item is `hidden`.
 */
export type FeatureView = 'on' | 'locked' | 'coming_soon' | 'hidden'

export interface FeatureDetail {
  view: FeatureView
  /** The plan that includes a locked feature, as the API names it (its key, `growth`), when it says. */
  plan: string | null
  /** That plan's name in both languages, as on the pricing page: show it with `planLabel()`. */
  planNames: { ar?: string; en?: string } | null
  /** Since when the feature is on for this workspace (ISO), when the API says. */
  newSince: string | null
  /** Has this person opened it since it was turned on? Unknown counts as seen: nothing is marked New by guesswork. */
  seen: boolean
  /** Announced date of a coming feature (ISO), when the API says. */
  expected: string | null
  /** The label next to an early feature, when staff gave it one. */
  badge: 'beta' | 'pilot' | null
  /** On for this workspace until then (ISO). */
  until: string | null
  /** This person asked to be told when it is ready. */
  notify: boolean
  /** The owner was already asked to upgrade for it. */
  upgradeRequested: boolean
  /** An owner hid it from their team, and whether this person may do that. Display only. */
  hiddenForTeam: boolean
  canHide: boolean
}

const VIEWS: readonly FeatureView[] = ['on', 'locked', 'coming_soon', 'hidden']
const str = (v: unknown): string | null => (typeof v === 'string' && v ? v : null)

/** `{ ar, en }`, each only when it is a word. */
function namesOf(v: unknown): { ar?: string; en?: string } | null {
  if (!v || typeof v !== 'object') return null
  const [ar, en] = [str((v as Record<string, unknown>).ar), str((v as Record<string, unknown>).en)]
  return ar || en ? { ...(ar ? { ar } : {}), ...(en ? { en } : {}) } : null
}

/**
 * The per-feature fields of `GET /workspace/features` (feature flags v2): `items`, a list of
 * `{ feature, view, plan, new_since, seen, expected_at, badge, until, notify, … }`. An object keyed by feature, `key`
 * for `feature` and `views` for `items` are read too. Anything malformed is skipped: the booleans still decide.
 */
export function parseFeatureDetails(data: unknown): Record<string, FeatureDetail> {
  if (!data || typeof data !== 'object') return {}
  const d = data as Record<string, unknown>
  const raw = d.items ?? d.views ?? d.details
  if (!raw || typeof raw !== 'object') return {}
  const entries: [string, unknown][] = Array.isArray(raw)
    ? raw.map((e): [string, unknown] => [str((e as Record<string, unknown> | null)?.key) ?? str((e as Record<string, unknown> | null)?.feature) ?? '', e])
    : Object.entries(raw)
  const out: Record<string, FeatureDetail> = {}
  for (const [key, value] of entries) {
    if (!key || !value || typeof value !== 'object') continue
    const e = value as Record<string, unknown>
    const view = VIEWS.find((v) => v === e.view)
    if (!view) continue
    const plan = e.plan && typeof e.plan === 'object' ? str((e.plan as Record<string, unknown>).name) : str(e.plan)
    out[key] = {
      view, plan, planNames: namesOf(e.plan_names), newSince: str(e.new_since), seen: e.seen !== false, expected: str(e.expected_at),
      badge: e.badge === 'beta' || e.badge === 'pilot' ? e.badge : null, until: str(e.until), notify: e.notify === true,
      upgradeRequested: e.upgrade_requested === true, hiddenForTeam: e.hidden_for_team === true, canHide: e.can_hide === true,
    }
  }
  return out
}

/**
 * How a feature shows for this seller. `features`: the on/off list (null: not loaded yet, or it could not be read:
 * then only the core features count as on, as before). A detail from the new fields wins over the boolean, except
 * that the server's `false` is never shown as on. A feature the API does not list is not gated.
 */
export function featureView(
  features: Readonly<Record<string, boolean>> | null | undefined,
  details: Readonly<Record<string, FeatureDetail>>,
  feature: string,
  core: readonly string[] = ['inbox', 'orders'],
): FeatureView {
  if (!features) return core.includes(feature) ? 'on' : 'hidden'
  const on = features[feature] ?? true
  const detail = details[feature]
  if (on) return detail && detail.view !== 'on' && feature in features ? detail.view : 'on'
  // off: locked or coming soon when the API says so; otherwise (today's contract, or absent from the new list) hidden
  return detail && detail.view !== 'on' ? detail.view : 'hidden'
}

/** A feature is "New" for 14 days after it was turned on, until this person opens it. */
export const NEW_FOR_DAYS = 14
export function featureIsNew(detail: FeatureDetail | undefined, now: number = Date.now()): boolean {
  if (!detail || detail.view !== 'on' || detail.seen || !detail.newSince) return false
  const since = new Date(detail.newSince).getTime()
  return !Number.isNaN(since) && now >= since && now - since < NEW_FOR_DAYS * 86_400_000
}

/** The mark a menu item gets for a feature's state (UiFeatureMark, UiSideGroup): one mark, or none. */
export function featureMark(view: FeatureView, isNew: boolean): 'new' | 'locked' | 'soon' | undefined {
  if (view === 'locked') return 'locked'
  if (view === 'coming_soon') return 'soon'
  return view === 'on' && isNew ? 'new' : undefined
}

/**
 * A page whose feature was `on` when the page opened and is not any more (Trik stopped it, or the plan changed):
 * shown as "turned off a moment ago" until the next page change, then it follows its new state.
 */
export function turnedOffInUse(viewAtOpen: FeatureView | null, viewNow: FeatureView): boolean {
  return viewAtOpen === 'on' && viewNow !== 'on'
}

/**
 * An owner hid it from the team (Settings › Features): everyone else's screens leave it out. Display only: the API
 * still answers, rules keep running. An unknown role counts as the team.
 */
export const hiddenFromMe = (detail: FeatureDetail | undefined, role: string | null | undefined): boolean => !!detail?.hiddenForTeam && role !== 'owner'
