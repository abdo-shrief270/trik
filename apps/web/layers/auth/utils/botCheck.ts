/**
 * The bot check on sign-up and password reset (#364): Cloudflare Turnstile. Its site key is a server's own setting, so it is
 * not in the build: the edge answers it at /bot-check.json (infra/edge/Caddyfile, TURNSTILE_SITE_KEY) and opens the
 * Content-Security-Policy for Cloudflare's host with it. `configured` (NUXT_PUBLIC_TURNSTILE_SITE_KEY) is for `pnpm dev`.
 * No key: nothing of this is on the page, and nothing is loaded from Cloudflare.
 */
export const TURNSTILE_SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
/** What the API's `bot-check:<action>` middleware expects in the token, per form. */
export type BotCheckAction = 'register' | 'forgot_password'
/** The token, as the field the API reads. Empty when there is no check here (or none came): the API decides then. */
export interface BotCheckProof { 'cf-turnstile-response'?: string }
/** What <BotCheck ref> gives a form. */
export interface BotCheckHandle { send: <T>(request: (proof: BotCheckProof) => Promise<T>) => Promise<T> }

export interface Turnstile {
  render: (box: HTMLElement, options: Record<string, unknown>) => string | null | undefined
  reset: (widget: string) => void
  remove: (widget: string) => void
}

export function parseSiteKey(v: unknown): string | null {
  return typeof v === 'string' && /^[0-9A-Za-z_-]{10,100}$/.test(v) ? v : null
}

let asked: Promise<string | null> | null = null

/** This server's site key, asked for once; `again` for a page that was open before the check was turned on. */
export function botCheckSiteKey(configured: unknown, again = false): Promise<string | null> {
  const own = parseSiteKey(configured)
  if (own) return Promise.resolve(own)
  if (again) asked = null
  // a form waits for this, also where there is no check: an answer that doesn't come is no key, and the form sends
  asked ??= fetch('/bot-check.json', { cache: 'no-cache', credentials: 'omit', signal: AbortSignal.timeout(5000) })
    .then((r) => {
      if (r.status >= 500) throw new Error(String(r.status))
      return r.ok ? r.json().catch(() => null) : null // without the edge the app answers its own page here: no key
    })
    .then((body) => parseSiteKey((body as { siteKey?: unknown } | null)?.siteKey))
    .catch(() => {
      asked = null // it did not arrive: the next one asks again
      return null
    })
  return asked
}

let loading: Promise<Turnstile> | null = null
let refused = false

/**
 * Did this page's own Content-Security-Policy refuse Cloudflare's script? A page keeps the policy it was opened with, so one that was open before
 * the site key was set can't have the check: only opening it again helps.
 */
export const pageIsTooOld = () => refused

/** Cloudflare's script, once per page. A blocked or lost one can be asked for again. */
export function loadTurnstile(patience = 20_000): Promise<Turnstile> {
  const here = () => (window as unknown as { turnstile?: Turnstile }).turnstile
  const now = here()
  if (now) return Promise.resolve(now)
  loading ??= new Promise<Turnstile>((resolve, reject) => {
    const tag = document.createElement('script')
    const onPolicy = (e: SecurityPolicyViolationEvent) => { if (e.blockedURI.startsWith(new URL(TURNSTILE_SCRIPT).origin)) refused = true }
    document.addEventListener('securitypolicyviolation', onPolicy)
    const fail = () => {
      clearTimeout(timer)
      loading = null
      tag.remove()
      reject(new Error('The bot check did not load.'))
    }
    const timer = setTimeout(fail, patience)
    tag.src = TURNSTILE_SCRIPT
    tag.async = true
    tag.onerror = fail
    tag.onload = () => {
      const api = here()
      if (!api) return fail()
      clearTimeout(timer)
      resolve(api)
    }
    document.head.append(tag)
  })
  return loading
}
