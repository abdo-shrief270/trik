import { listenToWindowMessages, loadFacebookSdk } from '../../settings/utils/facebookSdk'
import { clearPending, limitReached, localFailure, onboardingFailure, readPending, runMetaSignup, savePending, type OnboardingFailure, type WaNumber } from '../../settings/utils/whatsappSetup'

/**
 * Connecting a WhatsApp number (#48) for the setup and the problems page: the provider's signup (a redirect, Meta's own
 * window, or the demo provider outside production), and how it ended. The rules are the ones of Settings › WhatsApp
 * (whatsappSetup.ts): the one-time state stays in this browser, and a signup that can still be finished is retried, never
 * started again. A redirecting provider sends the person back to Settings › WhatsApp, which finishes the connection.
 */
export function useWhatsAppConnect() {
  const session = useSessionStore()
  const { reload, limit, active, byId } = useWhatsAppNumbers()
  type Stage = 'intro' | 'starting' | 'provider' | 'demo' | 'completing' | 'failed' | 'connected'
  const stage = ref<Stage>('intro')
  const failure = ref<OnboardingFailure | null>(null)
  const failedAt = ref<string | null>(null)
  /** The API's id of the request that failed: what support needs to find it. */
  const reference = ref<string | null>(null)
  const provider = ref('')
  const connected = ref<WaNumber | null>(null)
  let attempt: { id: string; body: Record<string, unknown> } | null = null

  const store = () => (import.meta.client ? window.sessionStorage : null)
  const ws = () => session.workspaceId ?? ''
  const emailVerified = computed(() => session.user?.email_verified !== false)
  const full = computed(() => limitReached(limit.value))
  const number = computed(() => (connected.value ? byId(connected.value.id) ?? connected.value : null))
  const busy = computed(() => stage.value === 'starting' || stage.value === 'provider' || stage.value === 'completing')

  function fail(f: OnboardingFailure, request: string | null = null) {
    failure.value = f
    failedAt.value = new Date().toISOString()
    reference.value = request
    stage.value = 'failed'
  }
  function failWith(e: unknown) {
    const p = e instanceof ApiError ? e.problem : toProblem(0, null)
    const f = onboardingFailure(p)
    // a signup that can still be finished stays in this browser; anything else is over
    if (f.action !== 'retry') { clearPending(store(), ws()); attempt = null }
    fail(f, p.requestId ?? null)
  }
  async function start() {
    if (busy.value) return
    stage.value = 'starting'
    failure.value = null
    attempt = null
    try {
      const { data } = await call(useApi().POST('/whatsapp/onboarding', { params: inWorkspaceOnce(), body: {} }))
      provider.value = data.provider
      savePending(store(), ws(), { id: data.id, state: data.state ?? '', provider: data.provider, expiresAt: data.expires_at ?? null })
      const launch = data.launch
      if (launch?.kind === 'redirect' && launch.url && /^https:\/\//i.test(launch.url)) {
        stage.value = 'provider'
        window.location.assign(launch.url)
      } else if (launch?.kind === 'embedded_signup') {
        stage.value = 'provider'
        let result: Awaited<ReturnType<typeof runMetaSignup>>
        try {
          result = await runMetaSignup(launch.config ?? {}, { loadSdk: loadFacebookSdk, listen: listenToWindowMessages })
        } catch {
          clearPending(store(), ws())
          return fail(localFailure('sdk-blocked'))
        }
        await complete(data.id, result ? { state: data.state ?? '', ...result } : { state: data.state ?? '', error: 'cancelled' })
      } else if (launch?.kind === 'instant') stage.value = 'demo'
      else {
        clearPending(store(), ws())
        fail(localFailure('sdk-blocked'))
      }
    } catch (e) {
      failWith(e)
    }
  }
  async function complete(id: string, body: Record<string, unknown>) {
    stage.value = 'completing'
    attempt = { id, body }
    try {
      const { data } = await call(useApi().POST('/whatsapp/onboarding/{onboarding}/complete', { params: { ...inWorkspaceOnce(), path: { onboarding: id } }, body: body as { state: string } }))
      clearPending(store(), ws())
      attempt = null
      await reload()
      connected.value = data.number ?? null
      stage.value = 'connected'
    } catch (e) {
      failWith(e)
    }
  }
  /** The demo provider (outside production): the person picks how the signup ends. */
  function finishDemo(outcome: string, phone: string) {
    const pending = readPending(store(), ws())
    if (!pending) return fail(localFailure('state-missing'))
    const digits = toWesternDigits(phone).replace(/\D/g, '')
    void complete(pending.id, { state: pending.state, outcome, ...(digits ? { phone: digits } : {}) })
  }
  const again = () => void (failure.value?.action === 'retry' && attempt ? complete(attempt.id, attempt.body) : start())
  function back() {
    failure.value = null
    stage.value = 'intro'
  }
  return { stage, failure, failedAt, reference, provider, number, busy, limit, active, emailVerified, full, start, finishDemo, again, back }
}
