import createClient, { type Middleware } from 'openapi-fetch'
import type { paths } from '~/types/api'

/**
 * The typed API client (types generated from packages/contracts/openapi/trik.v1.yaml: `pnpm api:types`).
 *
 * - Session cookie (Sanctum, `credentials: include`); on writes the XSRF token is fetched once and sent back.
 * - The current workspace goes in X-Workspace-Id; writes carry an Idempotency-Key.
 * - `call(api.GET('/auth/me'))` returns the data or throws one ApiError (problem+json, network, anything).
 */
type Client = ReturnType<typeof createClient<paths>>

/** The last problem the API answered (code and request id), sent with "Contact support" so support can find it. */
export const lastProblem: { code: string | null; request_id: string | null } = { code: null, request_id: null }
let client: Client | null = null

const SAFE = new Set(['GET', 'HEAD', 'OPTIONS'])

function cookie(name: string): string | null {
  const m = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`))
  return m ? decodeURIComponent(m[1]!) : null
}

export function useApi(): Client {
  if (client) return client

  const base = useRuntimeConfig().public.apiBase.replace(/\/$/, '')
  const origin = new URL(base).origin
  let csrf: Promise<unknown> | null = null

  const auth: Middleware = {
    async onRequest({ request }) {
      if (!SAFE.has(request.method)) {
        if (!cookie('XSRF-TOKEN')) {
          csrf ??= fetch(`${origin}/sanctum/csrf-cookie`, { credentials: 'include' }).finally(() => (csrf = null))
          await csrf
        }
        const token = cookie('XSRF-TOKEN')
        if (token) request.headers.set('X-XSRF-TOKEN', token)
        if (!request.headers.has('Idempotency-Key')) request.headers.set('Idempotency-Key', crypto.randomUUID())
      }
      const workspace = useSessionStore().workspaceId
      if (workspace && !request.headers.has('X-Workspace-Id')) request.headers.set('X-Workspace-Id', workspace)
      return request
    },
  }

  // an email that is not confirmed yet: these reads are all refused, so nothing is asked (confirmedEmail.ts)
  const unconfirmed: Middleware = {
    onRequest({ request, schemaPath }) {
      if (useSessionStore().user?.email_verified !== false || !needsConfirmedEmail(request.method, schemaPath)) return undefined
      return Response.json({ status: 403, code: 'email-not-verified', title: 'Forbidden' }, { status: 403 })
    },
  }

  // a workspace suspended by Trik (#423) answers 423 on every workspace route, and maintenance mode (#434) answers
  // 503 to writes: show a banner instead of errors
  const suspension: Middleware = {
    async onResponse({ response, schemaPath }) {
      if (response.status === 404) recheckFeatures(schemaPath)
      if (response.status === 423) {
        const body = await response.clone().json().catch(() => null)
        if (isSuspension(response.status, body)) useSessionStore().suspended = true
      }
      // the last problem, for a support request's context: its code and request id only (never the body)
      if (!response.ok) {
        const body = await response.clone().json().catch(() => null) as { code?: unknown; request_id?: unknown } | null
        if (body && typeof body.code === 'string') lastProblem.code = body.code
        if (body && typeof body.request_id === 'string') lastProblem.request_id = body.request_id
      }
      // maintenance mode (#434): writes answer 503 with the message; show the banner at once
      if (response.status === 503) {
        const message = maintenanceMessage(response.status, await response.clone().json().catch(() => null))
        if (message) useNoticesStore().sawMaintenance(message)
      }
      return response
    },
  }

  client = createClient<paths>({ baseUrl: base, credentials: 'include', headers: { Accept: 'application/json' } })
  client.use(unconfirmed)
  client.use(auth)
  client.use(suspension)
  return client
}

/**
 * The workspace header the contract requires on workspace endpoints:
 * `api.GET('/orders', { params: { ...inWorkspace(), query: {...} } })`.
 */
export function inWorkspace(): { header: { 'X-Workspace-Id': string } } {
  const id = useSessionStore().workspaceId
  if (!id) throw new ApiError({ status: 400, code: 'workspace-header-missing' })
  return { header: { 'X-Workspace-Id': id } }
}

/**
 * The headers of a write the contract marks `idempotency:required`: the workspace and a new key for this action
 * (`api.POST('/whatsapp/test-number', { params: inWorkspaceOnce() })`). Reuse the returned object to retry the
 * same action with the same key.
 */
export function inWorkspaceOnce(): { header: { 'X-Workspace-Id': string; 'Idempotency-Key': string } } {
  return { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } }
}

const unanswered = new Set<() => void>()
/** Tells `heard` of every call that gets no answer (a lost network, a release, too many requests), until the returned function is called. */
export function onUnanswered(heard: () => void): () => void {
  unanswered.add(heard)
  return () => unanswered.delete(heard)
}
const noAnswer = (status: number) => status === 0 || status === 429 || status >= 500

/**
 * Unwraps an openapi-fetch result. A signed-out 401 resets the session and sends the user to sign in
 * (unless the caller handles it: `{ quiet401: true }`).
 */
export async function call<T>(
  request: Promise<{ data?: T; error?: unknown; response: Response }>,
  opts: { quiet401?: boolean } = {},
): Promise<T> {
  let res: { data?: T; error?: unknown; response: Response }
  try {
    res = await request
  } catch {
    for (const heard of [...unanswered]) heard()
    throw new ApiError(toProblem(0, null))
  }

  if (noAnswer(res.response.status)) for (const heard of [...unanswered]) heard()
  if (res.response.ok) return res.data as T

  const problem = toProblem(res.response.status, res.error)
  problem.retryAfter ??= retryAfterSeconds(res.response.headers?.get('Retry-After'))
  if (problem.status === 401 && !opts.quiet401) {
    const session = useSessionStore()
    if (session.user) {
      session.reset()
      await navigateTo({ path: '/sign-in', query: { next: useRoute().fullPath } })
    }
  }
  throw new ApiError(problem)
}
