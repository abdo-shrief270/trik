/**
 * What keeps each `useAsyncData` of the app true: the areas (the API's config/live.php) after which its key is read again
 * (useLiveData, mounted once in the layout), or why it stands still. A key is matched up to its first `:`.
 * tests/unit/liveCoverage.spec.ts fails for one that is not here: a new list is live, or says why not.
 */
export type LiveData = { areas: readonly string[]; /** Never two reads within so many milliseconds. */ gap?: number } | { still: string }

/** The numbers of a busy day move with every order: reports and summaries follow, without asking all the time. */
const NUMBERS = 30_000
const REPORT = 120_000

const FORM = 'a form: never replaced under the person who is typing'
const OWN_EVENT = 'its composable listens by itself'
const ORGANISATION = 'an organisation, across workspaces: read when the page opens'
const FIXED = 'never changes'

export const LIVE_DATA: Readonly<Record<string, LiveData>> = {
  // the shell
  features: { still: OWN_EVENT },
  permissions: { areas: ['access'] },
  'workspace-settings': { areas: ['workspace'] },
  setup: { areas: ['numbers', 'templates', 'stores', 'members', 'workspace', 'payments', 'couriers', 'orders'], gap: 15_000 },
  'setup-extra': { areas: ['payments', 'couriers'] },
  'setup-stores': { areas: ['stores'] },
  'setup-first-order': { areas: ['orders'] },
  'setup-order-story': { areas: ['orders'] },
  'support:tickets': { areas: ['support'] },
  'support:access': { areas: ['support_access'] },
  members: { areas: ['members'] },
  // home, orders, confirmations
  'home-work': { still: OWN_EVENT },
  'home-report': { areas: ['orders'], gap: NUMBERS },
  'home-profit': { areas: ['profit'], gap: NUMBERS },
  'home-team': { still: OWN_EVENT },
  'board-report': { areas: ['orders'], gap: NUMBERS },
  'board-calls': { areas: ['calls'] },
  calls: { areas: ['calls'] },
  'call-order': { still: OWN_EVENT },
  order: { still: OWN_EVENT },
  'order-activity': { still: 'read again with the order it belongs to' },
  deposit: { still: 'read again with the order it belongs to' },
  attempts: { still: 'read again with the order it belongs to' },
  'order-risk': { still: 'read again with the order it belongs to' },
  'courier-suggestion': { still: 'read again with the order it belongs to' },
  'order-profit': { still: 'read again with the order it belongs to' },
  'order-stock': { still: 'the store\'s own answer, asked when somebody opens it' },
  'order-returns': { still: 'read again with the order it belongs to' },
  'address-request': { still: 'read again with the order it belongs to' },
  'risk-bands': { still: FORM },
  'courier-providers': { areas: ['couriers'] },
  governorates: { still: FIXED },
  districts: { still: FIXED },
  // customers and what is sent to them
  'consent-summary': { areas: ['consent'], gap: 5_000 },
  'campaign-segments': { areas: ['segments'] },
  'campaign-totals': { areas: ['campaigns'], gap: NUMBERS },
  'crm:segments': { areas: ['segments'] },
  'crm:pipeline': { areas: ['deals'] },
  automations: { areas: ['automations'] },
  'automations-archived': { areas: ['automations'] },
  'automations-summary': { areas: ['automations'], gap: NUMBERS },
  'automation-names': { areas: ['inbox_tools', 'members'] },
  'automation-recipes': { areas: ['automations', 'templates'] },
  'approved-templates': { areas: ['templates'] },
  'wa-numbers': { areas: ['numbers'] },
  'wa-templates': { areas: ['templates'] },
  'comment-accounts': { areas: ['channels'] },
  'channel-accounts': { areas: ['channels'] },
  'comment-rules': { areas: ['comments'] },
  'chat-link-options': { areas: ['chat_links', 'channels'] },
  'web-widgets': { areas: ['channels'] },
  'website-button': { still: FORM },
  // the shop
  stores: { areas: ['stores'] },
  store: { areas: ['stores'] },
  'store-keys': { areas: ['store_tools'] },
  'store-hooks': { areas: ['store_tools'] },
  'products:collections': { areas: ['catalog'] },
  'courier-scorecard': { areas: ['orders'], gap: REPORT },
  'couriers-settings': { still: FORM },
  'deposit-settings': { still: FORM },
  'payment-settings': { still: FORM },
  'selling-settings': { still: FORM },
  'risk-settings': { still: FORM },
  'risk-try-orders': { still: 'examples to try the rules on' },
  'risk-try': { still: 'examples to try the rules on' },
  'confirmation-settings': { still: FORM },
  'confirmation-report': { still: 'numbers beside a form' },
  // reports and money
  report: { areas: ['orders', 'campaigns', 'costs', 'profit'], gap: REPORT },
  'report-extra': { still: 'a period to compare with, or a side card: read with the page' },
  'results-card': { still: 'a weekly comparison' },
  'cost-meter': { still: OWN_EVENT },
  'message-budget': { still: FORM },
  'message-rates': { still: 'WhatsApp\'s price list' },
  'profit-settings': { still: FORM },
  'fx-rates': { areas: ['profit'] },
  'profit-month': { areas: ['profit'], gap: NUMBERS },
  'profit-example': { still: 'one example order beside a form' },
  'ad-accounts': { areas: ['profit'] },
  'billing-subscription': { areas: ['billing'] },
  'features-plan': { areas: ['billing', 'features'] },
  'feature-offer': { areas: ['billing', 'features'] },
  'feature-owner': { areas: ['members'] },
  // the team and the settings
  teams: { areas: ['teams'] },
  branches: { areas: ['teams'] },
  'team-members': { areas: ['members'] },
  'team-invitations': { areas: ['members'] },
  'team-roles': { areas: ['members'] },
  'team-seats': { areas: ['members', 'billing'] },
  'team-hours-people': { areas: ['members'] },
  'team-hours-roles': { areas: ['members'] },
  'agent-me': { still: FORM },
  'notification-prefs': { still: FORM },
  'permission-catalog': { still: FIXED },
  'ai-settings': { still: FORM },
  'ai-teams': { areas: ['teams'] },
  'ai-usage': { areas: ['ai'], gap: NUMBERS },
  'ai-results': { areas: ['ai'], gap: NUMBERS },
  developer: { areas: ['developer'] },
  privacy: { areas: ['privacy'] },
  retention: { still: FORM },
  'report-digest': { still: FORM },
  'report-schedules': { still: FORM },
  'audit-actions': { still: FIXED },
  'audit-people': { areas: ['members'] },
  sessions: { still: 'this person\'s devices: read when the page opens' },
  invite: { still: 'a page before signing in: no connection' },
  organisation: { still: ORGANISATION },
  'org-brands': { still: ORGANISATION },
  'org-transfers': { still: ORGANISATION },
  'org-billing': { still: ORGANISATION },
}

/** The entry of a key: `crm:segments:<workspace>` is `crm:segments`, `report-funnel` is `report`. Null: nobody declared it. */
export function liveDataName(key: string): string | null {
  const parts = key.split(':')
  for (const name of [parts.slice(0, 2).join(':'), parts[0]!]) if (name in LIVE_DATA) return name
  if (key.startsWith('report-extra-')) return 'report-extra'
  if (key.startsWith('report-')) return 'report'
  if (key.startsWith('invite-')) return 'invite'
  return key.startsWith('developer-') ? 'developer' : null
}
