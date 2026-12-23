import { listenToWindowMessages, loadFacebookSdk } from '../../settings/utils/facebookSdk'
import {
  RETURN_PARAMS,
  clearPending,
  localFailure,
  onboardingFailure,
  readOnboardingReturn,
  readPending,
  runMetaSignup,
  savePending,
  type OnboardingFailure,
  type WaNumber,
} from '../../settings/utils/whatsappSetup'
import { clearOrigin, saveOrigin, type ConnectStage } from '../utils/onboarding'

/** A failure as the screens show it: what stopped, when, and the reference support can look up. */
export interface ConnectFailure extends OnboardingFailure {
  /** When this browser learnt of it (ISO). */
  at: string
  /** The API's request id, when the failure came from the API. */
  requestId: string | null
}

interface ConnectState {
  workspace: string | null
  stage: ConnectStage
  failure: ConnectFailure | null
  provider: string
  connected: WaNumber | null
}

/** The last complete call, kept so "Try again" repeats it when the provider was down (never serialised). */
let attempt: { id: string; body: Record<string, unknown> } | null = null

/**
 * "Connect WhatsApp" for the onboarding screens (W51) and the problems page (W53): the same steps, requests and
 * safeguards as Settings › WhatsApp (`WaConnectFlow`), on the same API and the same signup kept in this browser, so
 * a connection started here can be finished there and the other way round.
 *
 *   intro → starting → provider (away, or the popup is open) → completing → connected
 *                                      ↘ demo (no real provider here) ↗        ↘ failed
 *
 * The state is shared (one flow per workspace): a failure met in onboarding is still there when the person opens
 * "Connection problems and fixes".
 */
export function useWaConnect(options: { origin?: 'onboarding' | 'settings' } = {}) {
  const session = useSessionStore()
  const route = useRoute()
  const router = useRouter()
  const { reload, byId } = useWhatsAppNumbers()
  const state = useState<ConnectState>('onboarding-wa-connect', () => ({ workspace: null, stage: 'intro', failure: null, provider: '', connected: null }))

  const store = () => (import.meta.client ? window.sessionStorage : null)
  const ws = () => session.workspaceId ?? ''
  // another workspace starts from the beginning: nothing of the last one's flow is shown
  watch(() => session.workspaceId, (id) => {
    if (state.value.workspace === (id ?? null)) return
    state.value = { workspace: id ?? null, stage: 'intro', failure: null, provider: '', connected: null }
    attempt = null
  }, { immediate: true })

  const set = (patch: Partial<ConnectState>) => (state.value = { ...state.value, ...patch })
  function fail(f: OnboardingFailure, requestId: string | null = null) {
    set({ stage: 'failed', failure: { ...f, at: new Date().toISOString(), requestId } })
  }
  function failWith(e: unknown) {
    const problem = e instanceof ApiError ? e.problem : toProblem(0, null)
    const f = onboardingFailure(problem)
    // a signup that can still be finished stays in this browser; anything else is over
    if (f.action !== 'retry') {
      clearPending(store(), ws())
      attempt = null
    }
    fail(f, problem.requestId ?? null)
  }

  async function start() {
    if (state.value.stage === 'starting' || state.value.stage === 'completing') return
    set({ stage: 'starting', failure: null })
    attempt = null
    try {
      const { data } = await call(useApi().POST('/whatsapp/onboarding', { params: inWorkspaceOnce(), body: {} }))
      set({ provider: data.provider })
      savePending(store(), ws(), { id: data.id, state: data.state ?? '', provider: data.provider, expiresAt: data.expires_at ?? null })
      // the provider sends the person back to Settings › WhatsApp: from onboarding, come back here instead
      if (options.origin === 'onboarding') saveOrigin(store(), ws(), 'whatsapp')
      else clearOrigin(store(), ws())
      const launch = data.launch
      if (launch?.kind === 'redirect' && launch.url && /^https:\/\//i.test(launch.url)) {
        set({ stage: 'provider' })
        window.location.assign(launch.url)
      } else if (launch?.kind === 'embedded_signup') {
        set({ stage: 'provider' })
        await meta(data.id, data.state ?? '', launch.config ?? {})
      } else if (launch?.kind === 'instant') {
        set({ stage: 'demo' })
      } else {
        clearPending(store(), ws())
        fail(localFailure('sdk-blocked'))
      }
    } catch (e) {
      failWith(e)
    }
  }

  async function meta(id: string, signupState: string, config: Record<string, unknown>) {
    let result: Awaited<ReturnType<typeof runMetaSignup>>
    try {
      result = await runMetaSignup(config, { loadSdk: loadFacebookSdk, listen: listenToWindowMessages })
    } catch {
      clearPending(store(), ws())
      return fail(localFailure('sdk-blocked'))
    }
    await complete(id, result ? { state: signupState, ...result } : { state: signupState, error: 'cancelled' })
  }

  async function complete(id: string, body: Record<string, unknown>) {
    set({ stage: 'completing' })
    attempt = { id, body }
    try {
      const { data } = await call(useApi().POST('/whatsapp/onboarding/{onboarding}/complete', { params: { ...inWorkspaceOnce(), path: { onboarding: id } }, body: body as { state: string } }))
      clearPending(store(), ws())
      clearOrigin(store(), ws())
      attempt = null
      await reload()
      set({ stage: 'connected', connected: data.number ?? null, failure: null })
    } catch (e) {
      failWith(e)
    }
  }

  /** The demo provider (outside production): nothing leaves Trik, so the person picks how the signup ends. */
  function finishDemo(outcome: string, phone: string) {
    const pending = readPending(store(), ws())
    if (!pending) return fail(localFailure('state-missing'))
    const digits = toWesternDigits(phone).replace(/\D/g, '')
    void complete(pending.id, { state: pending.state, outcome, ...(digits ? { phone: digits } : {}) })
  }

  /** The failure's own button: the same call again when the provider was down, else a new signup. */
  function again() {
    if (state.value.failure?.action === 'retry' && attempt) void complete(attempt.id, attempt.body)
    else void start()
  }
  function back() {
    set({ stage: 'intro', failure: null })
  }

  /**
   * The provider sent the person back to this page: believe the address only with the state this browser kept.
   * Call it from `onMounted` of the page the return lands on.
   */
  function handleReturn() {
    const returned = readOnboardingReturn(route.query as Record<string, unknown>, readPending(store(), ws()))
    if (returned.kind === 'none') return
    void router.replace({ query: Object.fromEntries(Object.entries(route.query).filter(([k]) => !(RETURN_PARAMS as readonly string[]).includes(k))) })
    if (returned.kind === 'complete' || returned.kind === 'cancelled') void complete(returned.id, { ...returned.body })
    else if (returned.kind === 'expired') {
      clearPending(store(), ws())
      fail(localFailure('onboarding-expired'))
    } else fail(localFailure(returned.kind === 'forged' ? 'state-forged' : 'state-missing'))
  }

  /** A signup left half-way in this browser (the person came back by hand). */
  const resumable = () => !!readPending(store(), ws())

  return {
    stage: computed(() => state.value.stage),
    failure: computed(() => state.value.failure),
    provider: computed(() => state.value.provider),
    /** The number just connected, as the list has it now (its webhook check arrives later). */
    connected: computed(() => (state.value.connected ? byId(state.value.connected.id) ?? state.value.connected : null)),
    start,
    again,
    back,
    finishDemo,
    handleReturn,
    resumable,
  }
}
