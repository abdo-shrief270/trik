/**
 * What the API answers only to someone who confirmed their email (its `verified.email` routes), by the first part of the
 * path. Until then every one of these reads is a 403, and opening Home alone asked for fifteen of them: useApi answers
 * them itself, with the same problem. A part that is not listed is asked for (the API decides), and so is every write
 * someone makes. EmailGateTest (apps/api) compares this list with the routes.
 */
const CONFIRMED_ONLY = new Set([
  'ai', 'analytics', 'automations', 'billing', 'calls', 'campaigns', 'catalog', 'channels', 'chat-links', 'commerce', 'compliance', 'confirmation', 'contacts', 'couriers', 'crm',
  'developer', 'inbox', 'media', 'message-costs', 'notifications', 'order-views', 'orders', 'payments', 'profit', 'returns', 'risk', 'search', 'selling', 'team', 'website-button', 'whatsapp',
])
/** Open to anyone, whatever its first part says. */
const OPEN = new Set(['/billing/plans'])
/** What the app sends by itself, without anyone pressing anything. */
const BACKGROUND = new Set(['/realtime/token', '/team/agents/me/heartbeat'])

export function needsConfirmedEmail(method: string, path: string): boolean {
  if (method !== 'GET') return BACKGROUND.has(path)
  return !OPEN.has(path) && CONFIRMED_ONLY.has(path.split('/')[1] ?? '')
}
