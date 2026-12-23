/**
 * What this workspace still needs before it can confirm orders (the home checklist, and the empty states that
 * point at the missing step). Each step's state comes from an API read; the reads are shared between the callers.
 */
export function useSetup() {
  const session = useSessionStore()
  const { settings } = useWorkspaceSettings()

  /**
   * One step's state from an API read: done/todo from the data. A 403 is either an unverified email (these
   * features refuse unverified accounts, even the owner's) or a missing permission (agents).
   */
  async function probe(read: () => Promise<boolean>): Promise<StepState> {
    try {
      return (await read()) ? 'done' : 'todo'
    } catch (e) {
      if (e instanceof ApiError && e.status === 404) return 'soon' // not rolled out for this workspace yet
      if (!(e instanceof ApiError) || e.status !== 403) return 'unknown'
      return e.code === 'email-not-verified' ? 'needsEmail' : 'noAccess'
    }
  }

  const { data: setup, status } = useAsyncData(
    () => `setup:${session.workspaceId}`,
    async () => {
      const api = useApi()
      const numbers = await call(api.GET('/whatsapp/numbers', { params: inWorkspace() }))
        .then((r) => (r.data ?? []).filter((n) => n.status === 'active'))
        .catch((e: unknown) => e)
      const whatsapp = await probe(async () => {
        if (numbers instanceof Error || !Array.isArray(numbers)) throw numbers
        return numbers.length > 0
      })
      const [template, confirmation, store, team, firstOrder] = await Promise.all([
        // the step after a number: an approved template on one of them (Meta reviews it first)
        whatsapp !== 'done'
          ? Promise.resolve<StepState>(whatsapp === 'todo' ? 'todo' : whatsapp)
          : (async (): Promise<StepState> => {
              try {
                const lists = await Promise.all((numbers as { id?: string }[]).map((n) =>
                  call(api.GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: n.id ?? '' } } })).then((r) => r.data ?? []),
                ))
                return templateState(lists.flat().map((tpl) => tpl.status ?? ''))
              } catch (e) {
                return probe(() => Promise.reject(e))
              }
            })(),
        probe(async () => !!(await call(api.GET('/confirmation/settings', { params: inWorkspace() }))).data?.enabled),
        probe(async () => ((await call(api.GET('/commerce/stores', { params: inWorkspace() }))).data ?? []).some((s) => s.status === 'active')),
        probe(async () => ((await call(api.GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 2 } } }))).data?.length ?? 0) > 1),
        // the board counts every order past confirmation (confirmed, shipped, delivered…) in its Confirmed stage
        probe(async () => ((await call(api.GET('/orders/board', { params: { ...inWorkspace(), query: { stage: 'confirmed', per_page: 1 } } }))).counts?.confirmed ?? 0) > 0),
      ])
      return { whatsapp, template, confirmation, store, team, firstOrder }
    },
    { watch: [() => session.workspaceId, () => session.user?.email_verified] },
  )

  /** "I don't have a store" finishes the step; a store connected later finishes it by itself. */
  const store = computed(() => storeState(setup.value?.store, settings.value?.without_store))
  const steps = computed(() => setupSteps({ email: session.user?.email_verified ? 'done' : 'todo', twoFactor: session.user?.two_factor ? 'done' : 'todo', ...setup.value, store: store.value }))
  return { steps, status, complete: computed(() => setupComplete(steps.value)), doneCount: computed(() => steps.value.filter((s) => s.state === 'done').length) }
}
