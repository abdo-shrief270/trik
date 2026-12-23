import type { StepState } from '~/utils/setup'
import { currentOnboardingStep, onboardingComplete, onboardingProgress, onboardingSteps, onboardingUnknown } from '../utils/onboarding'

/**
 * The onboarding steps of the current workspace (W50 to W52), each from an API read. WhatsApp, the store, the
 * confirmation rules and the team come from the same reads as the home checklist (useSetup); the payment gateway
 * and the couriers are read here. A feature that is not rolled out for the workspace answers 404: its step is
 * left out.
 */
export function useOnboarding() {
  const session = useSessionStore()
  const { steps: setup, status: setupStatus } = useSetup()

  async function probe(read: () => Promise<boolean>): Promise<StepState> {
    try {
      return (await read()) ? 'done' : 'todo'
    } catch (e) {
      if (e instanceof ApiError && e.status === 404) return 'soon'
      if (!(e instanceof ApiError) || e.status !== 403) return 'unknown'
      return e.code === 'email-not-verified' ? 'needsEmail' : 'noAccess'
    }
  }

  const { data: extra, status: extraStatus, refresh: refreshExtra } = useAsyncData(
    () => `onboarding:${session.workspaceId}`,
    async () => {
      const api = useApi()
      const [payments, couriers] = await Promise.all([
        probe(async () => ((await call(api.GET('/payments/accounts', { params: inWorkspace() }))).data ?? []).some((a) => a.status === 'active')),
        probe(async () => ((await call(api.GET('/couriers/accounts', { params: inWorkspace() }))).data ?? []).some((a) => a.status === 'active')),
      ])
      return { payments, couriers }
    },
    { watch: [() => session.workspaceId] },
  )

  const of = (id: string): StepState => setup.value.find((s) => s.id === id)?.state ?? 'unknown'
  const steps = computed(() => onboardingSteps({
    whatsapp: of('whatsapp'),
    store: of('store'),
    payments: extra.value?.payments ?? 'unknown',
    couriers: extra.value?.couriers ?? 'unknown',
    rules: of('confirmation'),
    team: of('team'),
  }))

  const pending = computed(() => setupStatus.value === 'pending' || setupStatus.value === 'idle' || extraStatus.value === 'pending' || extraStatus.value === 'idle')
  /** Read everything again (after a number or a store was connected). */
  async function refresh() {
    await Promise.all([refreshNuxtData(`setup:${session.workspaceId}`), refreshExtra()])
  }

  return {
    steps,
    /** The home checklist's steps (email, template, first order…), for what onboarding only mentions. */
    setup,
    pending,
    /** Every read failed or has not answered: there is nothing to show yet. */
    unknown: computed(() => onboardingUnknown(steps.value)),
    progress: computed(() => onboardingProgress(steps.value)),
    current: computed(() => currentOnboardingStep(steps.value)),
    complete: computed(() => onboardingComplete(steps.value)),
    refresh,
  }
}
