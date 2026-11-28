/** Pure helpers for the admin app (tested in tests/unit). */

export interface ApiProblem {
  status: number
  code: string
  detail?: string
  errors?: Record<string, string[]>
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
}

/** Any failed response body as a problem (problem+json from the API, anything else from a proxy). */
export function toProblem(status: number, body: unknown): ApiProblem {
  if (body && typeof body === 'object' && typeof (body as { code?: unknown }).code === 'string') {
    const b = body as { code: string; detail?: unknown; errors?: unknown }
    return {
      status,
      code: b.code,
      detail: typeof b.detail === 'string' ? b.detail : undefined,
      errors: b.errors && typeof b.errors === 'object' ? (b.errors as Record<string, string[]>) : undefined,
    }
  }
  return { status, code: status === 0 ? 'network' : status === 404 ? 'not-found' : status >= 500 ? 'server-error' : 'generic' }
}

/** What to do with a failed admin request. */
export function failureKind(p: ApiProblem): 'signed-out' | 'step-up' | 'other' {
  // 404 on /admin/* means "not staff, or no longer": the admin API hides itself
  if (p.code === 'admin-session-expired' || p.status === 404 || p.status === 401) return p.code === 'step-up-required' ? 'step-up' : 'signed-out'
  return 'other'
}

/** Does the staff member have this platform permission? (The API checks again on every request.) */
export function hasPermission(permissions: readonly string[] | undefined, permission: string): boolean {
  return !!permissions?.includes(permission)
}

/** One line for an audit event, e.g. "GET /v1/admin/audit · 200". */
export function auditSummary(e: { action: string; request?: Record<string, unknown>; data?: Record<string, unknown> }): string {
  if (e.action !== 'request') return e.action
  const method = typeof e.request?.method === 'string' ? e.request.method : ''
  const path = typeof e.request?.path === 'string' ? e.request.path : ''
  const status = e.data?.status
  return [method && path ? `${method} ${path}` : 'request', status !== undefined ? String(status) : ''].filter(Boolean).join(' · ')
}
