/**
 * The admin session and API client. The token lives in sessionStorage (gone with the tab) and is sent as a bearer
 * token: nothing is shared with the seller app. A 404 or 401 from /v1/admin means the session is over (or never was):
 * back to sign-in. A 401 `step-up-required` asks for a fresh authenticator code, then retries once.
 */
import createClient, { type Client } from 'openapi-fetch'
import type { components, paths } from '~/types/api'

export type Staff = components['schemas']['Staff']

const TOKEN_KEY = 'trik.admin.token'

export function useAdminSession() {
  const token = useState<string | null>('admin-token', () => (import.meta.client ? sessionStorage.getItem(TOKEN_KEY) : null))
  const staff = useState<Staff | null>('admin-staff', () => null)
  /** GET /admin/me got no answer about the session (rate limited, no network, the API restarting): app.vue says so, and the session stays. */
  const unavailable = useState<ApiProblem | null>('admin-unavailable', () => null)

  function set(t: string, s: Staff) {
    token.value = t
    staff.value = s
    sessionStorage.setItem(TOKEN_KEY, t)
  }

  function clear() {
    token.value = null
    staff.value = null
    unavailable.value = null
    useStepUp().mark(new Date(0).toISOString()) // the next session starts with its own code
    sessionStorage.removeItem(TOKEN_KEY)
    // what was looked at stays with whoever looked: the next person in this tab starts clean
    useHqCounts().clear()
    useHqCommand().forget()
    useState('desk-q').value = ''
  }

  /** Who is signed in. Only the API saying so ends a session (adminCall clears it then); anything else is kept for another try. */
  async function load() {
    try {
      staff.value = (await adminCall(() => useAdminApi().GET('/admin/me'))).data
      unavailable.value = null
    } catch (e) {
      if (token.value) unavailable.value = e instanceof ApiError ? e.problem : { status: 0, code: 'network' }
    }
  }

  const can = (permission: string) => hasPermission(staff.value?.permissions, permission)

  return { token, staff, unavailable, set, clear, load, can }
}

/** How long a fresh code counts (the API's `platform.step-up`): signing in and stepping up both start it. */
const STEP_UP_MS = 10 * 60_000

/** Resolved by StepUpDialog: the code typed, or null when cancelled. */
export function useStepUp() {
  const pending = useState<((code: string | null) => void) | null>('admin-step-up', () => null)
  // when the last code stops counting, as the API said it: only decides whether a dialog asks for the code itself.
  // The API is the judge: when it still answers `step-up-required`, adminCall asks.
  const until = useState<number>('admin-step-up-until', () => 0)
  const fresh = () => until.value - 15_000 > Date.now()
  function mark(validUntil?: string) {
    until.value = validUntil ? Date.parse(validUntil) : Date.now() + STEP_UP_MS
  }
  async function confirm(code: string) {
    mark((await adminCall(() => useAdminApi().POST('/admin/step-up', { body: { code } }), true)).data.valid_until)
  }

  function ask(): Promise<string | null> {
    pending.value?.(null) // one box, one question: an older one is answered "no", never left waiting
    return new Promise((resolve) => (pending.value = resolve))
  }

  function answer(code: string | null) {
    pending.value?.(code)
    pending.value = null
  }

  return { pending, ask, answer, fresh, mark, confirm }
}

/** When somebody last pressed, typed or scrolled here. */
let touchedAt = Date.now()
const UNATTENDED_MS = 60_000
if (import.meta.client) for (const e of ['pointerdown', 'keydown', 'wheel', 'touchstart']) window.addEventListener(e, () => (touchedAt = Date.now()), { passive: true, capture: true })

let client: Client<paths> | null = null

export function useAdminApi(): Client<paths> {
  if (client) return client
  const base = useRuntimeConfig().public.apiBase
  client = createClient<paths>({ baseUrl: base, headers: { Accept: 'application/json' } })
  client.use({
    onRequest({ request }) {
      const { token } = useAdminSession()
      if (token.value) request.headers.set('Authorization', `Bearer ${token.value}`)
      // a screen that reads by itself must not keep the session of somebody who left
      if (Date.now() - touchedAt > UNATTENDED_MS) request.headers.set('X-Unattended', '1')
      return request
    },
  })
  return client
}

/**
 * A plain 404 means "not staff, or no longer", or only that this one thing is gone (a workspace that was deleted while its page is open, an
 * address an older API doesn't have after a rollback). Screens read by themselves now, so they meet it without a press: ask who we are.
 */
async function stillStaff(): Promise<boolean> {
  try {
    const { status } = (await useAdminApi().GET('/admin/me')).response
    return status !== 401 && status !== 404
  } catch {
    return true // no answer says nothing about the session
  }
}

/**
 * Runs an admin call and unwraps it: throws ApiError on failure. Signs out on an ended session; on step-up, asks for
 * a code, steps up, and retries the call once. `quiet`: a read nobody asked for (a live change); one that finds nothing any more
 * is no reason to sign out, the next press says it.
 */
export async function adminCall<T>(run: () => Promise<{ data?: T; error?: unknown; response: Response }>, retried = false, quiet = false): Promise<T> {
  let res: { data?: T; error?: unknown; response: Response }
  try {
    res = await run()
  } catch {
    throw new ApiError({ status: 0, code: 'network' })
  }
  if (res.response.ok) return res.data as T

  const problem = toProblem(res.response.status, res.error)
  const kind = failureKind(problem)
  if (kind === 'signed-out' && !(problem.status === 404 && (quiet || await stillStaff()))) {
    useAdminSession().clear()
    await navigateTo('/sign-in')
  }
  if (kind === 'step-up' && !retried) {
    const code = await useStepUp().ask()
    if (code) {
      await useStepUp().confirm(code)
      return adminCall(run, true)
    }
  }
  throw new ApiError(problem)
}
