import type { Both } from './i18n'

export interface Session { state: 'linked' | 'unlinked' | 'off'; shop: string | null }
export interface Money { amount: number; currency: string; text: Both }
export interface Reason { code: string; label: Both }
export interface Summary {
  date: string
  timezone: string
  numbers: { cod_orders: number; confirmed: number; confirmed_without_agent: number; needs_call: number; oldest_needs_call_at: string | null; cancelled_before_shipping: number; cancelled_amount: Money }
  needs_call: { order_id: string; external_id: string; number: string; customer_name: string | null; total: Money; reason: Reason }[]
  connection: {
    store: { status: string; last_event_at: string | null }
    whatsapp: { status: 'connected' | 'disconnected' | 'none'; number: string | null; quality: 'good' | 'medium' | 'low' | null; disconnected_at: string | null }
    automatic_confirmation: boolean
    waiting_orders: number
    needs_call_after: number
  }
  setup: { store: boolean; whatsapp: boolean; message: boolean; test: boolean }
  last_order_at: string | null
  settings_revision: string
  app_url: string
  links: { app: string; needs_call: string; waiting: string; whatsapp: string; confirmation: string }
}
export interface SettingsValues {
  enabled: boolean
  template: string | null
  language: string
  remind_after: number | null
  needs_call_after: number
  quiet_hours: { from: string; to: string } | null
  tag_when_confirmed: boolean | null
  cancel_in_store: boolean | null
}
export interface Settings extends SettingsValues {
  revision: string
  options: { templates: { name: string; language: string; label: Both }[] | null; remind_after: number[]; needs_call_after: number[]; quiet_hours: boolean }
}

export class ApiError extends Error {
  constructor(readonly status: number, readonly code: string, readonly problem: Record<string, unknown> = {}) {
    super(`${status} ${code}`)
  }

  /** The API's own words about a field, by its name. */
  field(name: string): boolean {
    return typeof this.problem.errors === 'object' && this.problem.errors !== null && name in this.problem.errors
  }
}

/**
 * Every request carries Shopify's ID token, asked for each time (it lives a minute), and nothing else: no cookie is sent or
 * kept, so the page works where third-party cookies don't and never holds a Trik session. A refused token is asked for
 * again once: App Bridge may hand out one with seconds left.
 */
export async function request<T>(method: 'GET' | 'POST' | 'PUT', path: string, body?: unknown, headers: Record<string, string> = {}): Promise<T> {
  for (let attempt = 0; ; attempt++) {
    const token = await shopify.idToken()
    let response: Response
    try {
      response = await fetch(`/v1/${path}`, {
        method,
        credentials: 'omit',
        signal: AbortSignal.timeout(30_000), // longer than the edge waits for a release: then it is an error, not a spinner
        headers: { Accept: 'application/json', Authorization: `Bearer ${token}`, ...(body === undefined ? {} : { 'Content-Type': 'application/json' }), ...headers },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
      })
    } catch {
      throw new ApiError(0, 'network')
    }
    if (response.status === 401 && attempt === 0) continue
    const answer = (await response.json().catch(() => ({}))) as { data?: T; code?: string } & Record<string, unknown>
    if (!response.ok || answer.data === undefined) throw new ApiError(response.status, answer.code ?? 'unknown', answer)
    return answer.data
  }
}

export const api = {
  session: () => request<Session>('GET', 'shopify-page/session'),
  startLink: () => request<{ url: string; expires_at: string }>('POST', 'shopify-page/link'),
  finishLink: (digits: string) => request<Session>('POST', 'shopify-page/link/finish', { digits }),
  summary: () => request<Summary>('GET', 'store-pages/summary'),
  settings: () => request<Settings>('GET', 'store-pages/settings'),
  saveSettings: (revision: string, change: Partial<SettingsValues>) => request<Settings>('PUT', 'store-pages/settings', { expected_revision: revision, ...change }),
  // the key makes a second click the same message, not another one
  sendTest: (phone: string, key: string) => request<{ status: string }>('POST', 'store-pages/test-message', { phone }, { 'Idempotency-Key': key }),
}
