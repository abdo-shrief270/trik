/**
 * The API answers every error with RFC 9457 problem+json (App\Support\Http\Problem): a stable `code`, and
 * `errors` per field on 422. This turns any failure into one shape the UI can switch on, and picks the
 * message key to show in the visitor's language. Server text is English; we show our own copy.
 */
export interface ApiProblem {
  status: number
  code: string
  detail?: string
  errors?: Record<string, string[]>
  requestId?: string
  /** Seconds to wait before trying again (429 and some 503s: `retry_after`, or the Retry-After header). */
  retryAfter?: number
  /** Why, where one code has several causes (`billing-required`, `coupon-invalid`). */
  reason?: string
  /** The newer reply, on 409 `conversation-changed` (someone else answered this customer meanwhile). */
  message?: Record<string, unknown>
  /**
   * The rest of the problem body, for codes that carry their own fields (`failure_code` on `onboarding-closed`,
   * `limit` and `plan` on `plan-number-limit`, `problems` on `template-invalid`). Read it defensively.
   */
  extra?: Record<string, unknown>
}

export class ApiError extends Error {
  readonly problem: ApiProblem

  constructor(problem: ApiProblem) {
    super(problem.detail ?? problem.code)
    this.name = 'ApiError'
    this.problem = problem
  }

  get status() {
    return this.problem.status
  }

  get code() {
    return this.problem.code
  }

  /** The first server message for a field (422), or undefined. */
  field(name: string): string | undefined {
    return this.problem.errors?.[name]?.[0]
  }
}

/** The problem inside whatever a failed read left (useAsyncData wraps what was thrown as `cause`). */
export function apiProblem(e: unknown): ApiProblem {
  if (e instanceof ApiError) return e.problem
  const cause = e && typeof e === 'object' && 'cause' in e ? (e as { cause: unknown }).cause : undefined
  return cause instanceof ApiError ? cause.problem : { status: 500, code: 'server-error' }
}

/** Builds the problem from a failed response's status and parsed body (anything, even HTML from a proxy). */
export function toProblem(status: number, body: unknown): ApiProblem {
  if (body && typeof body === 'object' && 'code' in body && typeof (body as { code: unknown }).code === 'string') {
    const b = body as { code: string; detail?: unknown; errors?: unknown; request_id?: unknown; retry_after?: unknown; reason?: unknown; message?: unknown }
    return {
      status,
      code: b.code,
      detail: typeof b.detail === 'string' ? b.detail : undefined,
      errors: isErrorMap(b.errors) ? b.errors : undefined,
      requestId: typeof b.request_id === 'string' ? b.request_id : undefined,
      retryAfter: retryAfterSeconds(b.retry_after),
      reason: typeof b.reason === 'string' ? b.reason : undefined,
      message: b.message && typeof b.message === 'object' && !Array.isArray(b.message) ? (b.message as Record<string, unknown>) : undefined,
      extra: body as Record<string, unknown>,
    }
  }

  return { status, code: status === 0 ? 'network' : status >= 500 ? 'server-error' : `http-${status}` }
}

/** A Retry-After value in seconds (a number or a numeric string, as the header carries it), else undefined. */
export function retryAfterSeconds(v: unknown): number | undefined {
  const n = typeof v === 'number' ? v : typeof v === 'string' && /^\d+$/.test(v.trim()) ? Number(v) : Number.NaN
  return Number.isFinite(n) && n >= 0 ? Math.ceil(n) : undefined
}

function isErrorMap(v: unknown): v is Record<string, string[]> {
  return !!v && typeof v === 'object' && Object.values(v).every((x) => Array.isArray(x) && x.every((s) => typeof s === 'string'))
}

/** Problem codes the UI has its own copy for (i18n: errors.<code>). Everything else falls back by status. */
const KNOWN = new Set([
  'network', 'server-error', 'unauthenticated', 'forbidden', 'not-found', 'rate-limited', 'validation-failed',
  'email-not-verified', 'conflict', 'unavailable',
  // Trik's maintenance mode (#434)
  'maintenance',
  // team (Workspaces module)
  'owner-only', 'beyond-own-permissions', 'already-a-member', 'last-owner', 'cannot-change-own-role', 'invitation-limit',
  'invitation-closed',
  // phones are masked for this person (#85): no search by number
  'pii-required',
  // confirmation power-ups (#190–#193): the call queue, holds and deposits
  'call-claimed', 'call-closed', 'call-not-claimed', 'not-in-call-team', 'too-many-dials', 'order-on-hold', 'order-not-held',
  'deposit-required', 'deposit-open', 'deposit-not-open', 'order-not-pending', 'not-cod', 'links-unavailable',
  // the bot check on sign-up and password reset (#364); the last one is the page's own (BotCheck.vue)
  'bot-check-failed', 'bot-check-unavailable', 'bot-check-first',
])

/** The i18n key for a toast or form-level message. */
export function problemMessageKey(p: ApiProblem): string {
  if (KNOWN.has(p.code)) return `errors.${p.code}`
  if (p.code === 'workspace-suspended') return 'ui.problem.suspended.body' // not "try again": it will not get better
  if (p.status === 0) return 'errors.network'
  if (p.status === 401) return 'errors.unauthenticated'
  if (p.status === 403) return 'errors.forbidden'
  if (p.status === 404) return 'errors.not-found'
  if (p.status === 429) return 'errors.rate-limited'
  if (p.status >= 500) return 'errors.server-error'
  return 'errors.generic'
}

/**
 * Sign-in failures come back as a 422 on `email` with Laravel's English text (lang/en/auth.php): show our own
 * copy for the two we know, so Arabic users never see English.
 */
export function signInFailureKey(p: ApiProblem): string {
  const msg = p.errors?.email?.[0] ?? ''
  if (/too many/i.test(msg)) return 'auth.errors.throttled'
  if (p.code === 'validation-failed' && p.errors?.email) return 'auth.errors.failed'
  return problemMessageKey(p)
}

/** Is this response Trik's suspension of the workspace (#423)? */
export function isSuspension(status: number, body: unknown): boolean {
  return status === 423 && !!body && typeof body === 'object' && (body as { code?: unknown }).code === 'workspace-suspended'
}

/** Is this response Trik's maintenance mode (#434)? Returns its message in both languages. */
export function maintenanceMessage(status: number, body: unknown): { ar?: string | null; en?: string | null } | null {
  if (status !== 503 || !body || typeof body !== 'object' || (body as { code?: unknown }).code !== 'maintenance') return null
  const m = (body as { message?: unknown }).message
  return m && typeof m === 'object' ? (m as { ar?: string | null; en?: string | null }) : {}
}

/** A failure worth trying again by itself: no network, rate limited, or a gateway/proxy hiccup (not a 500: that is a bug). */
export function isTransient(e: unknown): boolean {
  return e instanceof ApiError && (e.status === 0 || e.status === 429 || (e.status >= 502 && e.status <= 504))
}

/** The longest Retry-After worth waiting for on the user's behalf; past it the caller shows the error (and "Try again"). */
export const MAX_RETRY_AFTER_MS = 10_000

/**
 * Runs `fn`, trying again after each delay while it fails transiently (isTransient). Other errors are thrown at once.
 * A server that says when to come back (Retry-After) is waited for, if that is soon; otherwise the error is thrown
 * at once rather than asking again too early. `patience`: how long that may be, for a caller with a screen that counts down.
 */
export async function withRetry<T>(
  fn: () => Promise<T>,
  delays: number[] = [1500, 4000],
  sleep: (ms: number) => Promise<void> = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
  patience: number = MAX_RETRY_AFTER_MS,
): Promise<T> {
  for (let attempt = 0; ; attempt++) {
    try {
      return await fn()
    } catch (e) {
      const delay = delays[attempt]
      if (delay === undefined || !isTransient(e)) throw e
      const after = e instanceof ApiError && e.problem.retryAfter !== undefined ? e.problem.retryAfter * 1000 : 0
      if (after > patience) throw e
      await sleep(Math.max(delay, after))
    }
  }
}

/** Which "Trik cannot open" card a failed session read gets (C8): being updated, no connection here, no answer, asked to wait, or a fault of ours. */
export function cantLoadKind(p: Pick<ApiProblem, 'status' | 'code'>, online: boolean): 'updating' | 'offline' | 'unreachable' | 'busy' | 'fault' {
  if (p.status === 0) return online ? 'unreachable' : 'offline'
  if (p.status === 503) return 'updating'
  if (p.status === 429) return 'busy'
  return p.status === 502 || p.status === 504 ? 'unreachable' : 'fault'
}
