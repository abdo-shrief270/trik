/**
 * Links to the user guides in the Help Center on the marketing site: https://trik.chat/help/<slug> (Arabic) and
 * https://trik.chat/en/help/<slug> (English). The address is one setting, `public.helpUrl` (NUXT_PUBLIC_HELP_URL).
 * The guides live in docs/guides/<ar|en>/<slug>.md; apps/landing builds the pages from them.
 *
 * Every in-app help link goes through `helpUrl(topic, locale)`, and every topic is listed here, so a guide that is
 * renamed or missing is caught in one place (tests/unit/shell.spec.ts checks the list against docs/guides: each guide
 * in both languages, its front matter, and the anchors topics point at). How to add a guide: docs/guides/README.md.
 */
export const HELP_GUIDES = [
  'getting-started',
  'guided-setup',
  'connect-whatsapp',
  'own-meta-app',
  'pay-meta',
  'message-templates',
  'connect-store',
  'custom-store-api',
  'developer-api',
  'confirmation-rules',
  'payments',
  'confirmation-board',
  'call-queue',
  'address-capture',
  'refusal-risk',
  'inbox',
  'quick-replies',
  'comments',
  'notifications',
  'command-bar',
  'orders',
  'courier-labels',
  'returns',
  'customers',
  'segments',
  'deals',
  'tasks',
  'products',
  'shipping-updates',
  'team-and-roles',
  'account-security',
  'team-and-hours',
  'branches',
  'live-team',
  'quality-and-targets',
  'audit-log',
  'workspace-settings',
  'results',
  'reports',
  'profit',
  'ad-results',
  'courier-report',
  'costs-and-budget',
  'campaigns',
  'automations',
  'ai-agent',
  'chat-links',
  'billing',
  'privacy-requests',
  'get-support',
  'features',
] as const
export type HelpGuide = (typeof HELP_GUIDES)[number]

/** A topic is a guide, or a section of one (`anchor` is the heading id). `index` is the list of guides. */
export const HELP_TOPICS = {
  index: { guide: null },
  'getting-started': { guide: 'getting-started' },
  'guided-setup': { guide: 'guided-setup' },
  'connect-whatsapp': { guide: 'connect-whatsapp' },
  'own-meta-app': { guide: 'own-meta-app' },
  'pay-meta': { guide: 'pay-meta' },
  'whatsapp-problems': { guide: 'connect-whatsapp', anchor: 'problems' },
  'number-health': { guide: 'connect-whatsapp', anchor: 'number-health' },
  'test-number': { guide: 'connect-whatsapp', anchor: 'test-number' },
  'message-templates': { guide: 'message-templates' },
  'template-library': { guide: 'message-templates', anchor: 'library' },
  'message-window': { guide: 'message-templates', anchor: '24-hour-window' },
  'template-status': { guide: 'message-templates', anchor: 'statuses' },
  'connect-store': { guide: 'connect-store' },
  'connect-woocommerce': { guide: 'connect-store', anchor: 'woocommerce' },
  'connect-sheets': { guide: 'connect-store', anchor: 'google-sheets' },
  'connect-custom': { guide: 'connect-store', anchor: 'custom-store' },
  'store-health': { guide: 'connect-store', anchor: 'store-health' },
  'custom-store-api': { guide: 'custom-store-api' },
  'store-webhooks': { guide: 'custom-store-api', anchor: 'webhooks' },
  'developer-api': { guide: 'developer-api' },
  'developer-keys': { guide: 'developer-api', anchor: 'keys' },
  'developer-webhooks': { guide: 'developer-api', anchor: 'webhooks' },
  'confirmation-rules': { guide: 'confirmation-rules' },
  payments: { guide: 'payments' },
  'payment-links': { guide: 'payments', anchor: 'links' },
  deposits: { guide: 'payments', anchor: 'deposits' },
  'confirmation-board': { guide: 'confirmation-board' },
  'board-stages': { guide: 'confirmation-board', anchor: 'tabs' },
  'board-row': { guide: 'confirmation-board', anchor: 'read-a-row' },
  'board-shortcuts': { guide: 'confirmation-board', anchor: 'keyboard-shortcuts' },
  'call-queue': { guide: 'call-queue' },
  'address-capture': { guide: 'address-capture' },
  'address-reading': { guide: 'address-capture', anchor: 'reading' },
  'refusal-risk': { guide: 'refusal-risk' },
  inbox: { guide: 'inbox' },
  'order-from-chat': { guide: 'inbox', anchor: 'create-order' },
  'inbox-notes': { guide: 'inbox', anchor: 'notes' },
  'inbox-tags': { guide: 'inbox', anchor: 'tags' },
  'inbox-snooze': { guide: 'inbox', anchor: 'snooze' },
  'inbox-collision': { guide: 'inbox', anchor: 'collision' },
  'quick-replies': { guide: 'quick-replies' },
  comments: { guide: 'comments' },
  'comment-rules': { guide: 'comments', anchor: 'rules' },
  notifications: { guide: 'notifications' },
  'command-bar': { guide: 'command-bar' },
  orders: { guide: 'orders' },
  'change-requests': { guide: 'orders', anchor: 'change-requests' },
  'order-shipping': { guide: 'orders', anchor: 'shipping' },
  'courier-labels': { guide: 'courier-labels' },
  'courier-accounts': { guide: 'courier-labels', anchor: 'accounts' },
  returns: { guide: 'returns' },
  'delivery-rescue': { guide: 'returns', anchor: 'rescue' },
  customers: { guide: 'customers' },
  'customer-value': { guide: 'customers', anchor: 'value' },
  'customer-flags': { guide: 'customers', anchor: 'flags' },
  'customer-block': { guide: 'customers', anchor: 'block' },
  'customer-fields': { guide: 'customers', anchor: 'custom-fields' },
  'customer-import': { guide: 'customers', anchor: 'import' },
  'customer-export': { guide: 'customers', anchor: 'export' },
  duplicates: { guide: 'customers', anchor: 'duplicates' },
  segments: { guide: 'segments' },
  deals: { guide: 'deals' },
  tasks: { guide: 'tasks' },
  products: { guide: 'products' },
  'stock-alerts': { guide: 'products', anchor: 'stock-alerts' },
  'shipping-updates': { guide: 'shipping-updates' },
  'review-request': { guide: 'shipping-updates', anchor: 'review-request' },
  'team-and-roles': { guide: 'team-and-roles' },
  roles: { guide: 'team-and-roles', anchor: 'roles' },
  'account-security': { guide: 'account-security' },
  'two-step': { guide: 'account-security', anchor: 'two-step' },
  'team-and-hours': { guide: 'team-and-hours' },
  'working-hours': { guide: 'team-and-hours', anchor: 'working-hours' },
  'auto-messages': { guide: 'team-and-hours', anchor: 'auto-messages' },
  'auto-assignment': { guide: 'team-and-hours', anchor: 'auto-assignment' },
  'response-targets': { guide: 'team-and-hours', anchor: 'response-targets' },
  'agent-status': { guide: 'team-and-hours', anchor: 'agent-status' },
  branches: { guide: 'branches' },
  'live-team': { guide: 'live-team' },
  'quality-and-targets': { guide: 'quality-and-targets' },
  'audit-log': { guide: 'audit-log' },
  'workspace-settings': { guide: 'workspace-settings' },
  'workspace-switch': { guide: 'workspace-settings', anchor: 'switch-workspace' },
  organisation: { guide: 'workspace-settings', anchor: 'organisation' },
  language: { guide: 'workspace-settings', anchor: 'language' },
  results: { guide: 'results' },
  'results-measured': { guide: 'results', anchor: 'measured' },
  reports: { guide: 'reports' },
  'reports-funnel': { guide: 'reports', anchor: 'funnel' },
  'reports-agents': { guide: 'reports', anchor: 'agents' },
  'reports-campaigns': { guide: 'reports', anchor: 'campaign-results' },
  'reports-email': { guide: 'reports', anchor: 'email' },
  profit: { guide: 'profit' },
  'product-costs': { guide: 'profit', anchor: 'product-costs' },
  'ad-results': { guide: 'ad-results' },
  'courier-report': { guide: 'courier-report' },
  'costs-and-budget': { guide: 'costs-and-budget' },
  'cost-budget': { guide: 'costs-and-budget', anchor: 'budget' },
  'cost-free': { guide: 'costs-and-budget', anchor: 'free' },
  'cost-estimate': { guide: 'costs-and-budget', anchor: 'campaign-estimate' },
  campaigns: { guide: 'campaigns' },
  'campaign-consent': { guide: 'campaigns', anchor: 'consent' },
  automations: { guide: 'automations' },
  'automation-recipes': { guide: 'automations', anchor: 'recipes' },
  'automation-runs': { guide: 'automations', anchor: 'runs' },
  'ai-agent': { guide: 'ai-agent' },
  'ai-knowledge': { guide: 'ai-agent', anchor: 'knowledge' },
  'chat-links': { guide: 'chat-links' },
  'website-button': { guide: 'chat-links', anchor: 'website-button' },
  'conversation-source': { guide: 'chat-links', anchor: 'conversation-source' },
  billing: { guide: 'billing' },
  'billing-trial': { guide: 'billing', anchor: 'trial' },
  'billing-usage': { guide: 'billing', anchor: 'usage' },
  'billing-plans': { guide: 'billing', anchor: 'change-plan' },
  'billing-export': { guide: 'billing', anchor: 'export' },
  'privacy-requests': { guide: 'privacy-requests' },
  'get-support': { guide: 'get-support' },
  features: { guide: 'features' },
} as const satisfies Record<string, { guide: HelpGuide | null; anchor?: string }>
export type HelpTopic = keyof typeof HELP_TOPICS

/**
 * The guide URL for a topic. `helpBase` is the Help Center's Arabic address (`https://trik.chat/help`); the English
 * pages are the same path under `/en` (`https://trik.chat/en/help`), as the landing site serves them. Pure:
 * `helpUrl` passes the configured address.
 */
export function buildHelpUrl(helpBase: string, topic: HelpTopic, locale: string): string {
  const entry: { guide: HelpGuide | null; anchor?: string } = HELP_TOPICS[topic]
  const [, origin = '', path = ''] = helpBase.replace(/\/+$/, '').match(/^([a-z]+:\/\/[^/]+)?(.*)$/i) ?? []
  const base = `${origin}${locale === 'en' ? '/en' : ''}${path}`
  return `${base}${entry.guide ? `/${entry.guide}` : ''}${entry.anchor ? `#${entry.anchor}` : ''}`
}

/** `helpUrl('inbox', locale)` → https://trik.chat/help/inbox. Open it in a new tab. */
export function helpUrl(topic: HelpTopic, locale: string): string {
  return buildHelpUrl(useRuntimeConfig().public.helpUrl as string, topic, locale)
}

/** The guide that explains the screen at `path` (the Help menu's "About this page" link), if there is one. */
export function helpTopicForPath(path: string): HelpTopic | null {
  const under = (p: string) => path === p || path.startsWith(`${p}/`)
  if (under('/setup')) return 'guided-setup'
  if (under('/confirmations/settings')) return 'confirmation-rules'
  if (under('/confirmations/calls')) return 'call-queue'
  if (under('/settings/profile') || under('/settings/security')) return 'account-security'
  if (under('/settings/features')) return 'features'
  if (under('/settings/team-hours')) return 'team-and-hours'
  if (under('/settings/branches')) return 'branches'
  if (under('/settings/team')) return 'team-and-roles'
  if (under('/settings/audit')) return 'audit-log'
  if (under('/settings/workspace')) return 'workspace-settings'
  if (under('/settings/billing') || under('/settings/organisation/billing')) return 'billing'
  if (under('/settings/organisation')) return 'organisation'
  if (under('/settings/whatsapp-problems')) return 'whatsapp-problems'
  if (under('/settings/whatsapp')) return 'connect-whatsapp'
  if (under('/settings/social')) return 'comments'
  if (under('/settings/website-chat')) return 'website-button'
  if (under('/settings/chat-links')) return 'chat-links'
  if (under('/settings/stores')) return 'connect-store'
  if (under('/settings/risk')) return 'refusal-risk'
  if (under('/settings/shipping')) return 'shipping-updates'
  if (under('/settings/payments')) return 'payments'
  if (under('/settings/ai')) return 'ai-agent'
  if (under('/settings/selling')) return 'products'
  if (under('/settings/privacy')) return 'privacy-requests'
  if (under('/settings/quick-replies')) return 'quick-replies'
  if (under('/settings/tags')) return 'inbox-tags'
  if (under('/settings/custom-fields')) return 'customer-fields'
  if (under('/settings/developers')) return 'developer-api'
  if (under('/settings/message-costs/products')) return 'product-costs'
  if (under('/settings/message-costs')) return 'costs-and-budget'
  if (under('/settings/report-emails')) return 'reports-email'
  if (under('/contacts/import')) return 'customer-import'
  if (under('/contacts/duplicates')) return 'duplicates'
  if (under('/contacts/segments')) return 'segments'
  if (under('/contacts/deals')) return 'deals'
  if (under('/contacts/tasks')) return 'tasks'
  if (under('/contacts')) return 'customers'
  if (under('/products')) return 'products'
  if (under('/inbox/comments')) return 'comments'
  if (under('/inbox')) return 'inbox'
  if (under('/notifications')) return 'notifications'
  if (under('/confirmations')) return 'confirmation-board'
  if (under('/orders/returns')) return 'returns'
  if (under('/orders/labels')) return 'courier-labels'
  if (under('/orders')) return 'orders'
  if (under('/campaigns/consent')) return 'campaign-consent'
  if (under('/campaigns')) return 'campaigns'
  if (under('/automations')) return 'automations'
  if (under('/results') || under('/reports/confirmation')) return 'results'
  if (under('/reports/costs')) return 'costs-and-budget'
  if (under('/reports/profit')) return 'profit'
  if (under('/reports/ads')) return 'ad-results'
  if (under('/reports/couriers')) return 'courier-report'
  if (under('/reports/funnel')) return 'reports-funnel'
  if (under('/reports/campaigns')) return 'reports-campaigns'
  if (under('/reports/agents/live')) return 'live-team'
  if (under('/reports/agents/quality')) return 'quality-and-targets'
  if (under('/reports/agents')) return 'reports-agents'
  if (under('/reports')) return 'reports'
  if (under('/support')) return 'get-support'
  if (path === '/') return 'getting-started'
  return null
}
