/**
 * What this workspace still needs before it can confirm orders (the home checklist, and the empty states that
 * point at the missing step): one read, shared between the callers. The API works out each step, and says itself what this
 * person's role may not see (`noAccess`) and what waits for them to confirm their email (`needsEmail`).
 */
export function useSetup() {
  const session = useSessionStore()
  const { settings } = useWorkspaceSettings()

  const { data: setup, status: asked } = useAsyncData(
    () => `setup:${session.workspaceId}`,
    async () => (session.workspaceId ? (await call(useApi().GET('/workspace/setup', { params: inWorkspace() }))).data : null),
    // two-step sign-in and "I don't have a store" each finish a step (confirming the email reads everything again: plugins/realtime.client.ts)
    { watch: [() => session.workspaceId, () => session.user?.two_factor, () => !!settings.value?.without_store] },
  )
  // nothing was asked before a workspace is known: that is not an answer yet
  const status = computed(() => (setup.value || asked.value === 'error' ? asked.value : 'pending'))
  const steps = computed(() => setupSteps(setup.value))
  return { steps, status, complete: computed(() => setupComplete(steps.value)), doneCount: computed(() => steps.value.filter((s) => s.state === 'done').length) }
}
