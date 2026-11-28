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

  function set(t: string, s: Staff) {
    token.value = t
    staff.value = s
    sessionStorage.setItem(TOKEN_KEY, t)
  }

  function clear() {
    token.value = null
    staff.value = null
    sessionStorage.removeItem(TOKEN_KEY)
  }

  const can = (permission: string) => hasPermission(staff.value?.permissions, permission)

  return { token, staff, set, clear, can }
}

/** Resolved by StepUpDialog: the code typed, or null when cancelled. */
export function useStepUp() {
  const pending = useState<((code: string | null) => void) | null>('admin-step-up', () => null)

  function ask(): Promise<string | null> {
    return new Promise((resolve) => (pending.value = resolve))
  }

  function answer(code: string | null) {
    pending.value?.(code)
    pending.value = null
  }

  return { pending, ask, answer }
}

let client: Client<paths> | null = null

export function useAdminApi(): Client<paths> {
  if (client) return client
  const base = useRuntimeConfig().public.apiBase
  client = createClient<paths>({ baseUrl: base, headers: { Accept: 'application/json' } })
  client.use({
    onRequest({ request }) {
      const { token } = useAdminSession()
      if (token.value) request.headers.set('Authorization', `Bearer ${token.value}`)
      return request
    },
  })
  return client
}

/**
 * Runs an admin call and unwraps it: throws ApiError on failure. Signs out on an ended session; on step-up, asks for
 * a code, steps up, and retries the call once.
 */
export async function adminCall<T>(run: () => Promise<{ data?: T; error?: unknown; response: Response }>, retried = false): Promise<T> {
  let res: { data?: T; error?: unknown; response: Response }
  try {
    res = await run()
  } catch {
    throw new ApiError({ status: 0, code: 'network' })
  }
  if (res.response.ok) return res.data as T

  const problem = toProblem(res.response.status, res.error)
  const kind = failureKind(problem)
  if (kind === 'signed-out') {
    useAdminSession().clear()
    await navigateTo('/sign-in')
  }
  if (kind === 'step-up' && !retried) {
    const code = await useStepUp().ask()
    if (code) {
      await adminCall(() => useAdminApi().POST('/admin/step-up', { body: { code } }), true)
      return adminCall(run, true)
    }
  }
  throw new ApiError(problem)
}
