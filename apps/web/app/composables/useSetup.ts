/**
 * What this workspace still needs before it can confirm orders (the home checklist, and the empty states that
 * point at the missing step). Each step's state comes from an API read; the reads are shared between the callers.
 */
export function useSetup() {
  const session = useSessionStore()
  const { settings } = useWorkspaceSettings()
  const { can, loaded: permsLoaded, settled } = usePermissions()

  /**
   * One step's state from an API read: done/todo from the data. A 403 is either an unverified email (these
   * features refuse unverified accounts, even the owner's) or a missing permission (agents). What this person's role
   * may not read (`permission`) is not asked for at all.
   */
  async function probe(permission: string, read: () => Promise<boolean>): Promise<StepState> {
    if (permsLoaded.value && !can(permission)) return 'noAccess'
    try {
      return (await read()) ? 'done' : 'todo'
    } catch (e) {
      if (e instanceof ApiError && e.status === 404) return 'soon' // not rolled out for this workspace yet
      if (!(e instanceof ApiError) || e.status !== 403) return 'unknown'
      return e.code === 'email-not-verified' ? 'needsEmail' : 'noAccess'
    }
  }

  const { data: setup, status: asked } = useAsyncData(
    () => `setup:${session.workspaceId}`,
    async () => {
      if (!settled.value) return null
      const api = useApi()
      let numbers: { id?: string }[] = []
      const whatsapp = await probe('whatsapp.numbers.view', async () => {
        numbers = ((await call(api.GET('/whatsapp/numbers', { params: inWorkspace() }))).data ?? []).filter((n) => n.status === 'active')
        return numbers.length > 0
      })
      const [template, confirmation, store, team, firstOrder] = await Promise.all([
        // the step after a number: an approved template on one of them (Meta reviews it first)
        whatsapp !== 'done'
          ? Promise.resolve<StepState>(whatsapp === 'todo' ? 'todo' : whatsapp)
          : (async (): Promise<StepState> => {
              if (permsLoaded.value && !can('whatsapp.templates.view')) return 'noAccess'
              try {
                const lists = await Promise.all(numbers.map((n) =>
                  call(api.GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: n.id ?? '' } } })).then((r) => r.data ?? []),
                ))
                return templateState(lists.flat().map((tpl) => tpl.status ?? ''))
              } catch (e) {
                return probe('whatsapp.templates.view', () => Promise.reject(e))
              }
            })(),
        probe('confirmation.settings.view', async () => !!(await call(api.GET('/confirmation/settings', { params: inWorkspace() }))).data?.enabled),
        probe('commerce.stores.view', async () => ((await call(api.GET('/commerce/stores', { params: inWorkspace() }))).data ?? []).some((s) => s.status === 'active')),
        probe('workspace.members.view', async () => ((await call(api.GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 2 } } }))).data?.length ?? 0) > 1),
        // the board counts every order past confirmation (confirmed, shipped, delivered…) in its Confirmed stage
        probe('orders.orders.view', async () => ((await call(api.GET('/orders/board', { params: { ...inWorkspace(), query: { stage: 'confirmed', per_page: 1 } } }))).counts?.confirmed ?? 0) > 0),
      ])
      return { whatsapp, template, confirmation, store, team, firstOrder }
    },
    { watch: [() => session.workspaceId, () => session.user?.email_verified, settled] },
  )
  // nothing was asked before the permissions were known: that is not an answer yet
  const status = computed(() => (settled.value && (setup.value || asked.value === 'error') ? asked.value : 'pending'))

  /** "I don't have a store" finishes the step; a store connected later finishes it by itself. */
  const store = computed(() => storeState(setup.value?.store, settings.value?.without_store))
  const steps = computed(() => setupSteps({ email: session.user?.email_verified ? 'done' : 'todo', twoFactor: session.user?.two_factor ? 'done' : 'todo', ...setup.value, store: store.value }))
  return { steps, status, complete: computed(() => setupComplete(steps.value)), doneCount: computed(() => steps.value.filter((s) => s.state === 'done').length) }
}
