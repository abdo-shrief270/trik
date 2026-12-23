/**
 * Pure logic of the shared feature pages: the locked page (W60), a feature that was just turned on (W61) and the
 * states every flagged page, menu item and button can be in (M9). Tested in tests/unit/featurePages.spec.ts.
 *
 * What a feature *is* for this seller comes from useFeatures() (GET /workspace/features). This file only decides
 * what the pages say about it.
 */
import type { IconName } from '../../ui/utils/icons'
import type { FeatureDetail, FeatureView } from '../../../app/utils/features'

/** The features with their own words on the locked and new pages; any other feature gets the general wording. */
export const FEATURE_STORIES = ['campaigns', 'automations'] as const
export type FeatureStory = (typeof FEATURE_STORIES)[number]

/** The features the shared pages can name (`featurePage.names.*`): what "What's new" may list. */
export const NAMED_FEATURES = ['campaigns', 'automations', 'deposits', 'risk_actions', 'risk', 'call_queue', 'reports', 'commerce', 'billing', 'upsell', 'order_checks', 'confirmation_ladder'] as const

export interface FeaturePageInfo {
  /** Where its strings live: `featurePage.stories.<story>`. */
  story: FeatureStory | 'general'
  icon: IconName
  /** Where the feature's own page is. */
  to: string | null
  /** The i18n key of its name (the same one the menu uses), or null: the general name is used. */
  name: string | null
}

const PAGES: Record<string, Omit<FeaturePageInfo, 'story'>> = {
  inbox: { icon: 'inbox', to: '/inbox', name: 'nav.inbox' },
  orders: { icon: 'orders', to: '/orders', name: 'nav.orders' },
  campaigns: { icon: 'megaphone', to: '/campaigns', name: 'nav.campaigns' },
  automations: { icon: 'bolt', to: '/automations', name: 'nav.automations' },
  reports: { icon: 'results', to: '/reports', name: 'nav.reports' },
}

/** What the shared pages know about a feature: its icon, its page and whose words to use. */
export function featurePage(feature: string): FeaturePageInfo {
  const known = PAGES[feature]
  const story = (FEATURE_STORIES as readonly string[]).includes(feature) ? (feature as FeatureStory) : 'general'
  return { story, icon: known?.icon ?? 'sparkle', to: known?.to ?? null, name: known?.name ?? null }
}

/** Which page a feature's state draws in place of its own (M9). `on` draws the feature's page. */
export type FeaturePageKind = 'on' | 'turned-off' | 'locked' | 'soon' | 'hidden'
export function featurePageKind(view: FeatureView, turnedOff: boolean): FeaturePageKind {
  if (turnedOff) return 'turned-off'
  if (view === 'locked') return 'locked'
  if (view === 'coming_soon') return 'soon'
  return view === 'hidden' ? 'hidden' : 'on'
}

export interface PlanLike {
  key: string
  name: string
  names?: { ar?: string; en?: string } | null
  currency: string
  monthly_price: number
  included_orders: number
  seats: number
  numbers: number
  daily_broadcast_limit: number
}

/**
 * The plan a locked feature names. The API gives the cheapest plan that includes it, as its key ("growth") or its
 * name ("Growth"): both are matched, case ignored. Null when the offer does not list it (then only the name shows).
 */
export function findPlan<P extends Pick<PlanLike, 'key' | 'name' | 'names'>>(plans: readonly P[] | null | undefined, ref: string | null | undefined): P | null {
  const want = ref?.trim().toLowerCase()
  if (!want || !plans) return null
  return plans.find((p) => p.key.toLowerCase() === want) ?? plans.find((p) => [p.name, p.names?.ar, p.names?.en].some((n) => n?.toLowerCase() === want)) ?? null
}

export type PlanLimitId = 'broadcast' | 'orders' | 'seats' | 'numbers'
export interface PlanLimit {
  id: PlanLimitId
  value: number
  /** What the seller has today, when it differs (so the line says what changes); null when unknown or the same. */
  today: number | null
}

/**
 * The limits of the plan that unlocks the feature, in the order the page lists them, each with today's value when
 * the bigger plan changes it. A limit of 0 is left out (the plan does not sell it).
 */
export function planLimits(target: PlanLike, current: PlanLike | null | undefined): PlanLimit[] {
  const rows: [PlanLimitId, keyof PlanLike][] = [['broadcast', 'daily_broadcast_limit'], ['orders', 'included_orders'], ['seats', 'seats'], ['numbers', 'numbers']]
  return rows
    .map(([id, field]) => {
      const value = Number(target[field]) || 0
      const now = current ? Number(current[field]) || 0 : null
      return { id, value, today: now !== null && now !== value ? now : null }
    })
    .filter((r) => r.value > 0)
}

export interface WhatsNewItem {
  feature: string
  since: string
  /** Not opened by this person yet: the dot. */
  unread: boolean
}

/**
 * "What's new" (W61): the features turned on for this workspace, newest first. Only what the API dates
 * (`new_since`) and shows as on; nothing is listed from memory or by guesswork. `limit`: how many the panel holds.
 */
export function whatsNew(details: Readonly<Record<string, FeatureDetail>>, now: number = Date.now(), limit = 5): WhatsNewItem[] {
  return Object.entries(details)
    .filter(([, d]) => d.view === 'on' && !!d.newSince && !Number.isNaN(new Date(d.newSince).getTime()) && new Date(d.newSince).getTime() <= now)
    .map(([feature, d]) => ({ feature, since: d.newSince as string, unread: !d.seen }))
    .sort((a, b) => new Date(b.since).getTime() - new Date(a.since).getTime() || a.feature.localeCompare(b.feature))
    .slice(0, limit)
}

/** "Today", "Yesterday" or the date: how the panel dates an entry. Calendar days in the viewer's own time zone. */
export function sinceDay(iso: string, now: Date = new Date()): 'today' | 'yesterday' | 'date' {
  const then = new Date(iso)
  const days = Math.round((Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) - Date.UTC(then.getFullYear(), then.getMonth(), then.getDate())) / 86_400_000)
  return days <= 0 ? 'today' : days === 1 ? 'yesterday' : 'date'
}

// The one tip of a new feature (W61) is shown once per person and device. Whether the *account* has seen the feature
// is the API's `seen`; this only remembers "Got it" here, so the tip does not come back before the next answer.
const TIP_KEY = (userId: string, feature: string) => `trik.feature.tip.${userId}.${feature}`

export function tipDismissed(store: Pick<Storage, 'getItem'> | null, userId: string | null | undefined, feature: string): boolean {
  try {
    return !!userId && store?.getItem(TIP_KEY(userId, feature)) === '1'
  } catch {
    return false
  }
}

export function dismissTip(store: Pick<Storage, 'setItem'> | null, userId: string | null | undefined, feature: string): void {
  try {
    if (userId) store?.setItem(TIP_KEY(userId, feature), '1')
  } catch {
    // blocked storage: the tip shows again on the next visit, nothing else is lost
  }
}

/**
 * Where the tip sits beside its menu item on a desktop (the rail is at the reading start): its top, and the inline
 * offset from the start edge. Null when the item is not on screen (a phone, a folded rail): the tip is then drawn
 * in the page. Kept inside the window: never above 8 px, never past the bottom.
 */
export function tipPlace(anchor: { top: number; bottom: number; left: number; right: number } | null, viewport: { width: number; height: number }, rtl: boolean, tipHeight = 132): { top: number; inlineStart: number } | null {
  if (!anchor || anchor.bottom <= 0 || anchor.top >= viewport.height || anchor.right - anchor.left <= 0) return null
  const top = Math.max(8, Math.min(anchor.top - 8, viewport.height - tipHeight - 8))
  const inlineStart = (rtl ? viewport.width - anchor.left : anchor.right) + 6
  return { top, inlineStart }
}

/** The groups a locked feature's side panel names (what will live here), per story: `featurePage.stories.<story>.side.*`. */
export const LOCKED_SIDE: Record<FeatureStory, { title: string; items: string[] }> = {
  campaigns: { title: 'campaigns', items: ['all', 'scheduled', 'sent', 'drafts', 'consent'] },
  automations: { title: 'automations', items: ['recipes', 'rules', 'runs'] },
}

export interface SampleCampaign {
  key: 'winter' | 'cart' | 'friday'
  tone: 'ok' | 'info' | 'mute'
  audience: number
  delivered: number | null
  read: number | null
  replies: number | null
  orders: number | null
  revenue: number | null
}

/**
 * The sample on the locked Campaigns page (W60, "What it looks like"). It is the approved drawing's sample shop and
 * is always shown under the word "Sample": never a seller's numbers, and never mixed with them.
 */
export const CAMPAIGN_SAMPLE: readonly SampleCampaign[] = [
  { key: 'winter', tone: 'ok', audience: 4820, delivered: 4790, read: 0.74, replies: 612, orders: 198, revenue: 231_400 },
  { key: 'cart', tone: 'info', audience: 1240, delivered: 1236, read: 0.81, replies: 302, orders: 117, revenue: 104_900 },
  { key: 'friday', tone: 'mute', audience: 860, delivered: null, read: null, replies: null, orders: null, revenue: null },
]
