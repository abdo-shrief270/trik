/**
 * What WhatsApp has cost today and this month, the free allowance and the budget (GET /message-costs/meter, #133).
 * One request shared by everything that shows it (home, the dashboard, the composer's marker). It follows the live
 * `message_costs.changed` hint (no amounts in it: we ask again, once per burst), and asks every minute while live
 * updates are down. Null where reports are off, or for someone who may not see them: callers show nothing.
 */
export function useCostMeter() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled, loaded } = useFeatures()
  const allowed = computed(() => loaded.value && enabled('reports') && can('analytics.reports.view'))

  const { data, status, refresh } = useAsyncData(
    () => `cost-meter:${session.workspaceId}`,
    async () => {
      if (!allowed.value) return null
      try {
        return (await call(useApi().GET('/message-costs/meter', { params: inWorkspace() }))).data ?? null
      } catch {
        return null
      }
    },
    { watch: [() => session.workspaceId, allowed] },
  )

  const soon = settle(() => refresh(), 2000)
  onRealtime((e) => (e.type === 'message_costs.changed' || e.type === 'message_costs.budget_alert' || e.type === 'resync') && allowed.value && soon())

  let timer: ReturnType<typeof setInterval> | undefined
  onMounted(() => (timer = setInterval(() => !realtimeConnected.value && allowed.value && document.visibilityState === 'visible' && void refresh(), 60_000)))
  onBeforeUnmount(() => clearInterval(timer))

  return { meter: data, status, refresh, allowed }
}
