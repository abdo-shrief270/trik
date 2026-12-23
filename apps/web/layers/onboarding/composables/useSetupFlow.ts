import { doneSteps, openStep, setupFlow, type SetupStepId } from '../utils/setupFlow'

/**
 * Where each step is done, for the steps the setup only points at. Couriers have no page yet: /settings/shipping has the
 * shipping messages, not the courier accounts. The step shows once the page that connects them is written here.
 */
export const SETUP_PAGES: Record<SetupStepId, string> = { whatsapp: '/settings/whatsapp', store: '/settings/stores', payments: '/settings/payments', couriers: '', rules: '/confirmations/settings', team: '/settings/team' }

/** The guided setup's steps with what is already done in this workspace, and the one that is open. */
export function useSetupFlow() {
  const route = useRoute()
  const router = useRouter()
  const session = useSessionStore()
  const { steps: checklist, status } = useSetup()
  const { optIn, loaded } = useFeatures()
  const { can } = usePermissions()

  // a page another part of the app adds later appears here by itself (the router knows it, a catch-all does not count)
  const hasPage = (id: SetupStepId) => { const to = SETUP_PAGES[id] ? router.resolve(SETUP_PAGES[id]) : null; return !!to && to.matched[0]?.path === to.path }

  // the two steps the home checklist does not have: an account with a payment gateway, and one with a courier
  const { data: extra, refresh } = useAsyncData(
    () => `setup-extra:${session.workspaceId}`,
    async () => {
      if (!session.workspaceId) return null
      const probe = async (id: SetupStepId, feature: string, permission: string, read: () => Promise<{ data?: unknown[] }>): Promise<StepState> => {
        if (!optIn(feature) || !hasPage(id)) return 'soon'
        if (!can(permission)) return 'noAccess'
        try { return (await read()).data?.length ? 'done' : 'todo' } catch (e) { return e instanceof ApiError && e.status === 404 ? 'soon' : 'unknown' }
      }
      const p = { params: inWorkspace() }
      const [payments, couriers] = await Promise.all([
        probe('payments', 'payment_links', 'payments.accounts.view', () => call(useApi().GET('/payments/accounts', p))),
        probe('couriers', 'couriers', 'couriers.accounts.view', () => call(useApi().GET('/couriers/accounts', p))),
      ])
      return { payments, couriers }
    },
    { watch: [() => session.workspaceId, loaded, () => can('workspace.members.view')], default: () => null },
  )
  const stateOf = (id: 'whatsapp' | 'store' | 'confirmation' | 'team' | 'template' | 'firstOrder' | 'email') => checklist.value.find((s) => s.id === id)?.state ?? 'unknown'
  const steps = computed(() => setupFlow({ whatsapp: stateOf('whatsapp'), store: stateOf('store'), payments: extra.value?.payments ?? 'soon', couriers: extra.value?.couriers ?? 'soon', rules: stateOf('confirmation'), team: stateOf('team') }, hasPage))
  const pending = computed(() => status.value !== 'success' && status.value !== 'error')
  // the first open step is decided once, when the answers are here: finishing one does not jump away from its result
  const settled = ref<SetupStepId | null>(null)
  watch(() => session.workspaceId, () => (settled.value = null))
  watch([pending, extra], ([p]) => { if (!p && extra.value && !settled.value) settled.value = openStep(steps.value, null) }, { immediate: true })
  const current = computed<SetupStepId>(() => openStep(steps.value, route.query.step ?? settled.value))
  const done = computed(() => doneSteps(steps.value))
  const go = (id: SetupStepId) => router.push({ path: '/setup', query: { step: id } })
  async function reload() {
    await Promise.all([refreshNuxtData(`setup:${session.workspaceId}`), refresh()])
  }
  return { steps, current, done, pending, stateOf, go, reload }
}
