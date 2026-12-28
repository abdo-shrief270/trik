/**
 * Pure logic of the app shell (layouts/default.vue and the App* components): which destinations exist, where each
 * one shows (rail, phone tab bar, "More" sheet), which one is current, and the order of the notices above the page.
 * Tested in tests/unit/shell.spec.ts.
 */
import type { IconName } from '../../layers/ui/utils/icons'
import type { FeatureView } from './features'

export type ShellSection = 'home' | 'inbox' | 'confirmations' | 'orders' | 'contacts' | 'campaigns' | 'automations' | 'results' | 'settings' | 'support'

/**
 * Features the API turns on per workspace (GET /workspace/features, #32). Where one is off its routes answer 404,
 * so the app hides its destinations and pages.
 */
export type ShellFeature = 'inbox' | 'orders' | 'commerce' | 'risk' | 'campaigns' | 'automations' | 'billing' | 'reports' | 'crm'
  // settings sections of the UI refresh (S11, S12, S18 to S20, S22, S28)
  | 'instagram' | 'messenger' | 'webchat' | 'payment_links' | 'deposits' | 'ai_agent' | 'ai_assist' | 'chat_commerce' | 'developer_api' | 'profit' | 'couriers'
  // reports on other modules' numbers
  | 'ad_spend' | 'supervision' | 'branches'

/** On everywhere unless Trik turns them off: shown while the list is loading, so the shell never starts empty. */
export const CORE_FEATURES: readonly ShellFeature[] = ['inbox', 'orders']

/** Features whose screens came after the list did: an API that does not name one does not have it. */
const LISTED_FEATURES: readonly ShellFeature[] = ['crm', 'chat_commerce']

/**
 * Is a feature on, from the workspace's list (`null`: not loaded yet, or it could not be read)? Without the list only
 * the core features show: a destination must not appear and then fail. A feature the API does not list is not gated.
 */
export function featureEnabled(features: Readonly<Record<string, boolean>> | null | undefined, feature: ShellFeature): boolean {
  if (!features) return CORE_FEATURES.includes(feature)
  if (LISTED_FEATURES.includes(feature)) return features[feature] === true
  return features[feature] ?? true
}

/**
 * Is an opt-in feature on (a screen Trik turns on per workspace, such as `whatsapp_onboarding`)? Unlike
 * `featureEnabled`, off until the list says `true`: the new screen must not flash where it is not turned on.
 */
export function optInEnabled(features: Readonly<Record<string, boolean>> | null | undefined, feature: string): boolean {
  return features?.[feature] === true
}

const FEATURES_KEY = (workspaceId: string) => `trik.features.${workspaceId}`

/** The last list of features read for a workspace (this tab's sessionStorage), or null. Used when the API cannot be reached. */
export function readCachedFeatures(store: Pick<Storage, 'getItem'> | null, workspaceId: string): Record<string, boolean> | null {
  try {
    const raw = store?.getItem(FEATURES_KEY(workspaceId))
    const v: unknown = raw ? JSON.parse(raw) : null
    if (!v || typeof v !== 'object' || Array.isArray(v)) return null
    return Object.fromEntries(Object.entries(v).filter((e): e is [string, boolean] => typeof e[1] === 'boolean'))
  } catch {
    return null
  }
}

export function cacheFeatures(store: Pick<Storage, 'setItem'> | null, workspaceId: string, features: Record<string, boolean>): void {
  try {
    store?.setItem(FEATURES_KEY(workspaceId), JSON.stringify(features))
  } catch {
    // a full or blocked storage only loses the fallback
  }
}

/** Forget every cached list and any WhatsApp signup left half-way (sign-out: the next account on this computer must not start from the previous one's). */
export function clearCachedFeatures(store: Pick<Storage, 'length' | 'key' | 'removeItem'> | null): void {
  try {
    if (!store) return
    const keys = Array.from({ length: store.length }, (_, i) => store.key(i)).filter((k): k is string => !!k && (k.startsWith('trik.features.') || k.startsWith('trik.wa.onboarding.')))
    keys.forEach((k) => store.removeItem(k))
  } catch {
    // blocked storage: nothing was cached
  }
}

/** Seconds before asking again after the list could not be read: 15, 30, 60, then every 2 minutes. */
export const featuresRetryDelay = (failures: number): number => [15, 30, 60][failures] ?? 120

/** The feature a work page needs (settings sections say so inside their own frame: see SETTINGS_NAV). */
export function featureForPath(path: string): ShellFeature | null {
  const under = (p: string) => path === p || path.startsWith(`${p}/`)
  if (under('/settings') || under('/confirmations/settings')) return null
  if (under('/inbox')) return 'inbox'
  if (under('/confirmations') || under('/orders')) return 'orders'
  if (under('/campaigns')) return 'campaigns'
  // segments, deals and follow-ups (W13 to W15); the catalogue and its stock alerts (W17)
  if (under('/contacts/segments') || under('/contacts/deals') || under('/contacts/tasks')) return 'crm'
  if (under('/products')) return 'chat_commerce'
  if (under('/automations')) return 'automations'
  // the reports area (#140–#145); the confirmation report is older and comes with orders
  if (under('/reports/confirmation')) return 'orders'
  // reports on other modules' numbers: profit and ads (#222–#224), couriers (#203), the live view and quality (WP27)
  if (under('/reports/profit')) return 'profit'
  if (under('/reports/ads')) return 'ad_spend'
  if (under('/reports/couriers')) return 'couriers'
  if (under('/reports/agents/live') || under('/reports/agents/quality')) return 'supervision'
  if (under('/reports')) return 'reports'
  return null
}

export interface ShellNavItem {
  id: ShellSection
  to: string
  icon: IconName
  /** The permission the member needs to see it (none: everyone). */
  permission?: string
  /** The feature it belongs to: shown only where that is on (see `useFeatures`). */
  feature?: ShellFeature
  /** On the phone tab bar; the rest sit in the "More" sheet. */
  tab?: boolean
  /** The i18n name under `nav.` and `nav.short.` when it is not the id (Results becomes Reports where reports are on). */
  label?: string
  /** Set by `shellNav`: the feature is not on for this workspace, but is shown and explains itself (M9). The link still works: the page says why. */
  mark?: 'locked' | 'soon' | 'new'
}

/** The i18n name of a destination: `t(\`nav.${navLabel(item)}\`)`. */
export const navLabel = (item: Pick<ShellNavItem, 'id' | 'label'>): string => item.label ?? item.id

/** Who may open the reports area: everything with `analytics.reports.view`; their own numbers with `analytics.performance.view`. */
export const REPORTS_PERMISSIONS = ['analytics.reports.view', 'analytics.performance.view'] as const

/**
 * Where "Reports" leads for this member, or null when they may see none: the dashboard, or straight to agent
 * performance for someone who only sees their own numbers.
 */
export function reportsHome(can: (permission: string) => boolean): string | null {
  if (can('analytics.reports.view')) return '/reports'
  return can('analytics.performance.view') ? '/reports/agents' : null
}

/** The work destinations, in order. Settings, Help and the account are separate (bottom of the rail, "More" sheet). */
export const SHELL_NAV: readonly ShellNavItem[] = [
  { id: 'home', to: '/', icon: 'home', tab: true },
  { id: 'inbox', to: '/inbox', icon: 'inbox', feature: 'inbox', tab: true },
  { id: 'confirmations', to: '/confirmations', icon: 'confirm', feature: 'orders', tab: true },
  { id: 'orders', to: '/orders', icon: 'orders', feature: 'orders', tab: true },
  { id: 'contacts', to: '/contacts', icon: 'users', permission: 'contacts.contacts.view' },
  { id: 'campaigns', to: '/campaigns', icon: 'megaphone', permission: 'campaigns.campaigns.view', feature: 'campaigns' },
  // rules that do the follow-up (W40 to W42): new screens on the /automations API
  { id: 'automations', to: '/automations', icon: 'bolt', permission: 'automations.automations.view', feature: 'automations' },
  { id: 'results', to: '/results', icon: 'results', permission: 'analytics.reports.view' },
]

/**
 * What this member sees: `rail` (desktop), `tabs` (phone tab bar, before "More") and `more` (on the More page).
 * A destination behind a feature needs the permission, and the feature must be on in this workspace, or shown as
 * locked / coming soon (`view`, from useFeatures: those keep their place with a mark, and their page explains
 * itself). Without `view` a feature that is off is hidden, as before.
 */
export function shellNav(
  can: (permission: string) => boolean,
  enabled: (feature: ShellFeature) => boolean = (f) => CORE_FEATURES.includes(f),
  view?: (feature: ShellFeature) => { view: FeatureView; isNew?: boolean },
): { rail: ShellNavItem[]; tabs: ShellNavItem[]; more: ShellNavItem[] } {
  // Where the reports area is on (#140), Results becomes Reports: the dashboard, with the before-and-after page inside it.
  const reports = enabled('reports') ? reportsHome(can) : null
  const state = (i: ShellNavItem) => (i.feature ? (view?.(i.feature) ?? { view: enabled(i.feature) ? 'on' as const : 'hidden' as const }) : { view: 'on' as const })
  const shown = (i: ShellNavItem) => (!i.permission || can(i.permission)) && (!i.feature || enabled(i.feature) || state(i).view === 'locked' || state(i).view === 'coming_soon')
  const marked = (i: ShellNavItem): ShellNavItem => {
    const s = state(i)
    const mark = !i.feature ? undefined : s.view === 'locked' ? 'locked' as const : s.view === 'coming_soon' ? 'soon' as const : s.isNew ? 'new' as const : undefined
    return mark ? { ...i, mark } : i
  }
  const rail = SHELL_NAV
    .filter((i) => (i.id === 'results' && reports) || shown(i))
    .map((i) => (i.id === 'results' && reports ? { ...i, to: reports, label: 'reports' } : marked(i)))
  // on the phone the numbers come first (the approved More screen, X1)
  const more = rail.filter((i) => !i.tab)
  return { rail, tabs: rail.filter((i) => i.tab), more: [...more.filter((i) => i.id === 'results'), ...more.filter((i) => i.id !== 'results')] }
}

/**
 * The section a path belongs to, for `aria-current` and the phone top bar. The confirmation rules page lives under
 * /confirmations but is a settings page; reports belong to Results.
 */
export function shellSection(path: string): ShellSection | null {
  const under = (p: string) => path === p || path.startsWith(`${p}/`)
  if (path === '/') return 'home'
  if (under('/confirmations/settings') || under('/settings')) return 'settings'
  if (under('/inbox')) return 'inbox'
  if (under('/confirmations')) return 'confirmations'
  if (under('/orders') || under('/products')) return 'orders' // the catalogue sits with the orders (W17)
  if (under('/contacts')) return 'contacts'
  if (under('/campaigns')) return 'campaigns'
  if (under('/automations')) return 'automations'
  if (under('/results') || under('/reports')) return 'results'
  if (under('/support')) return 'support'
  return null
}

/** "More" on the phone tab bar is current when the page is one the More page holds (not one of the four tabs), or the More page itself. */
export function moreIsCurrent(path: string): boolean {
  if (path === '/more' || path === '/help') return true
  const section = shellSection(path)
  return section !== null && !SHELL_NAV.some((i) => i.tab && i.id === section)
}

export type BannerKind = 'suspended' | 'offline' | 'maintenance' | 'incident' | 'billing' | 'verify' | 'live' | 'warning' | 'info'
export interface ShellBanner {
  id: string
  kind: BannerKind
}

const BANNER_ORDER: readonly BannerKind[] = ['suspended', 'offline', 'maintenance', 'incident', 'billing', 'verify', 'warning', 'live', 'info']

/** Most urgent first; notices of the same kind keep the order they came in. */
export function orderBanners<T extends ShellBanner>(banners: readonly T[]): T[] {
  return banners
    .map((b, i) => ({ b, i }))
    .sort((x, y) => BANNER_ORDER.indexOf(x.b.kind) - BANNER_ORDER.indexOf(y.b.kind) || x.i - y.i)
    .map((x) => x.b)
}

/**
 * Suspension, maintenance, incidents and the billing notice always show (they explain why things fail); of the rest, one shows when
 * nothing urgent does, and the others wait behind "+N" until the user opens them. `live`: how many of the rows
 * shown are announced (the ones not asked for).
 */
export function visibleBanners<T extends ShellBanner>(banners: readonly T[], expanded: boolean): { shown: T[]; hidden: number; live: number } {
  const ordered = orderBanners(banners)
  const pinned = ordered.filter((b) => PINNED_BANNERS.includes(b.kind)).length
  const first = Math.max(pinned, Math.min(1, ordered.length))
  return expanded ? { shown: ordered, hidden: 0, live: first } : { shown: ordered.slice(0, first), hidden: ordered.length - first, live: first }
}

/** Never behind "+N". */
export const PINNED_BANNERS: readonly BannerKind[] = ['suspended', 'offline', 'maintenance', 'incident', 'billing']

/** Colours and live-region role of a notice. Urgent kinds interrupt (`alert`); the rest are polite. */
export const BANNER_STYLE: Record<BannerKind, { tone: string; icon: IconName; role: 'alert' | 'status' }> = {
  suspended: { tone: 'bg-danger-bg text-danger', icon: 'alert', role: 'alert' },
  // this device lost its connection (M3): what is written is kept, and the app says so
  offline: { tone: 'bg-warning-bg text-warning', icon: 'offline', role: 'status' },
  maintenance: { tone: 'bg-warning-bg text-warning', icon: 'info', role: 'alert' },
  incident: { tone: 'bg-danger-bg text-danger', icon: 'alert', role: 'alert' },
  // a limited workspace or a failed payment (#149, #150): it explains why new campaigns are refused, without alarm
  billing: { tone: 'bg-warning-bg text-warning', icon: 'info', role: 'status' },
  verify: { tone: 'bg-warning-bg text-warning', icon: 'mail', role: 'status' },
  // the device is online and live updates are not coming: said quietly, the screens ask by themselves meanwhile
  live: { tone: 'bg-surface-page text-ink', icon: 'offline', role: 'status' },
  warning: { tone: 'bg-warning-bg text-warning', icon: 'alert', role: 'status' },
  info: { tone: 'bg-surface-page text-ink', icon: 'info', role: 'status' },
}

export interface SettingsNavItem {
  id: string
  to: string
  icon: IconName
  permission?: string
  /** Shown only where this feature is on (or locked / coming soon, with a mark). */
  feature?: ShellFeature
  /** Shown where any of these is on (Social channels: Instagram or Messenger). Used instead of `feature`. */
  anyFeature?: readonly ShellFeature[]
  /** Shown only to someone in the people list of the workspace's organisation. */
  organisation?: boolean
  /** Set by `settingsNav`: the feature is not on here, but the section is shown and explains itself (M9). */
  mark?: 'locked' | 'soon' | 'new'
  /** A section with several parts: any of these permissions opens it. */
  anyPermission?: readonly string[]
}
export interface SettingsNavGroup {
  id: 'you' | 'workspace' | 'channels' | 'selling' | 'inbox' | 'control'
  items: SettingsNavItem[]
}

/**
 * The settings sections, grouped as approved (S1 to S33). `/settings` itself is the menu on a phone (X4) and leads to
 * the profile from `md`. Pages below a section (`/settings/whatsapp/templates`) belong to it.
 */
export const SETTINGS_NAV: readonly SettingsNavGroup[] = [
  {
    id: 'you',
    items: [
      { id: 'profile', to: '/settings/profile', icon: 'user' },
      { id: 'security', to: '/settings/security', icon: 'lock' },
    ],
  },
  {
    id: 'workspace',
    items: [
      { id: 'workspace', to: '/settings/workspace', icon: 'store' },
      { id: 'team', to: '/settings/team', icon: 'users', permission: 'workspace.members.view' },
      // working hours, teams, assignment, automatic messages, response targets and the team panel (#59, #84, #58, #132, #231, #86)
      { id: 'teamHours', to: '/settings/team-hours', icon: 'clock', permission: 'workspace.teams.view', feature: 'inbox' },
      { id: 'branches', to: '/settings/branches', icon: 'building', permission: 'workspace.branches.view', feature: 'branches' },
      { id: 'organisation', to: '/settings/organisation', icon: 'building', organisation: true },
      { id: 'billing', to: '/settings/billing', icon: 'card', permission: 'billing.subscription.view', feature: 'billing' },
      { id: 'features', to: '/settings/features', icon: 'flag' },
    ],
  },
  {
    id: 'channels',
    items: [
      { id: 'whatsapp', to: '/settings/whatsapp', icon: 'chat', permission: 'whatsapp.numbers.view' },
      { id: 'stores', to: '/settings/stores', icon: 'store', permission: 'commerce.stores.view', feature: 'commerce' },
      { id: 'social', to: '/settings/social', icon: 'users', permission: 'channels.accounts.view', anyFeature: ['instagram', 'messenger'] },
      // the chat widgets (the `webchat` feature) and the plain WhatsApp button, which every workspace has
      { id: 'widget', to: '/settings/website-chat', icon: 'chat', permission: 'channels.links.view' },
      // tracked chat links, their QR codes and the website button (#139, #243)
      { id: 'chatLinks', to: '/settings/chat-links', icon: 'link', permission: 'channels.links.view' },
    ],
  },
  {
    id: 'selling',
    items: [
      { id: 'confirmation', to: '/confirmations/settings', icon: 'confirm', permission: 'confirmation.settings.view' },
      { id: 'risk', to: '/settings/risk', icon: 'alert', permission: 'risk.settings.view', feature: 'risk' },
      { id: 'shipping', to: '/settings/shipping', icon: 'truck', permission: 'couriers.settings.view' },
      { id: 'payments', to: '/settings/payments', icon: 'card', permission: 'payments.accounts.view', anyFeature: ['payment_links', 'deposits'] },
      { id: 'ai', to: '/settings/ai', icon: 'bolt', permission: 'ai.settings.view', anyFeature: ['ai_agent', 'ai_assist'] },
      { id: 'selling', to: '/settings/selling', icon: 'orders', permission: 'selling.settings.view', feature: 'chat_commerce' },
      // what WhatsApp costs, the monthly budget and its alerts (#133, #136)
      { id: 'messageCosts', to: '/settings/message-costs', icon: 'coin', permission: 'analytics.reports.view', anyFeature: ['reports', 'profit'] },
    ],
  },
  {
    // the inbox's own settings (#64, #68): everyone who replies keeps quick replies; tags need their permission
    id: 'inbox',
    items: [
      { id: 'quickReplies', to: '/settings/quick-replies', icon: 'bolt', permission: 'inbox.conversations.reply', feature: 'inbox' },
      { id: 'tags', to: '/settings/tags', icon: 'tag', permission: 'inbox.tags.manage', feature: 'inbox' },
      // the workspace's own fields on a customer's profile (#73)
      { id: 'customFields', to: '/settings/custom-fields', icon: 'users', permission: 'contacts.attributes.manage' },
    ],
  },
  {
    id: 'control',
    items: [
      // the digest and scheduled reports (#226, #227)
      { id: 'reportEmails', to: '/settings/report-emails', icon: 'results', permission: 'analytics.reports.view', feature: 'reports' },
      { id: 'privacy', to: '/settings/privacy', icon: 'shield', anyPermission: ['compliance.requests.view', 'compliance.retention.view', 'workspace.members.manage'] },
      { id: 'developers', to: '/settings/developers', icon: 'settings', permission: 'developer.api.manage', feature: 'developer_api' },
      { id: 'audit', to: '/settings/audit', icon: 'history', permission: 'workspace.audit.view' },
    ],
  },
]

/**
 * The groups this member may open (a group with nothing left is dropped). A section behind a feature shows where
 * the feature is on, or (with `view`, from useFeatures) locked or coming soon, with a mark: its page explains
 * itself. The organisation page only shows to someone in that organisation.
 */
export function settingsNav(
  can: (permission: string) => boolean,
  enabled: (feature: ShellFeature) => boolean = () => true,
  inOrganisation = false,
  view?: (feature: ShellFeature) => { view: FeatureView; isNew?: boolean },
): SettingsNavGroup[] {
  const features = (i: SettingsNavItem) => i.anyFeature ?? (i.feature ? [i.feature] : [])
  const state = (i: SettingsNavItem): SettingsNavItem['mark'] | 'on' | 'hidden' => {
    const fs = features(i)
    if (!fs.length) return 'on'
    const on = fs.filter((f) => enabled(f))
    if (on.length) return view && on.every((f) => view(f).isNew) ? 'new' : 'on'
    const views = fs.map((f) => view?.(f).view ?? 'hidden')
    return views.includes('locked') ? 'locked' : views.includes('coming_soon') ? 'soon' : 'hidden'
  }
  return SETTINGS_NAV.map((g) => ({
    ...g,
    items: g.items.flatMap((i): SettingsNavItem[] => {
      if ((i.permission && !can(i.permission)) || (i.anyPermission && !i.anyPermission.some(can)) || (i.organisation && !inOrganisation)) return []
      const s = state(i)
      return s === 'hidden' ? [] : s === 'on' ? [i] : [{ ...i, mark: s }]
    }),
  })).filter((g) => g.items.length > 0)
}

/**
 * The workspaces in the order the switcher lists them (by organisation, then the ones shared from someone else's):
 * Ctrl / Cmd + 1…9 picks by this position.
 */
export function switcherOrder<W extends { id?: string }>(organizations: readonly { workspaces?: readonly W[] }[], workspaces: readonly W[]): W[] {
  const inOrgs = organizations.flatMap((o) => o.workspaces ?? [])
  if (!organizations.length) return [...workspaces]
  const seen = new Set(inOrgs.map((w) => w.id))
  return [...inOrgs, ...workspaces.filter((w) => !seen.has(w.id))]
}

/** The settings section a path shows (`profile` for /settings). */
export function settingsSection(path: string): string | null {
  const items = SETTINGS_NAV.flatMap((g) => g.items)
  const hit = items.filter((i) => path === i.to || path.startsWith(`${i.to}/`)).sort((a, b) => b.to.length - a.to.length)[0]
  // the problems page (W53) belongs to WhatsApp, beside its own page and not below it
  return hit?.id ?? (path === '/settings' ? 'profile' : path === '/settings/whatsapp-problems' ? 'whatsapp' : null)
}
