/**
 * The shop's own risk line, for a screen that shows a score without it (the order page, Home, the call queue): the
 * bands of GET /confirmation/summary, so a score has the same colour everywhere. Asked once for everything on the page.
 * Null until it is here, or where risk is off: riskLevel() then uses the line a shop starts with.
 */
export function useRiskBands() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const on = computed(() => enabled('risk') && enabled('orders') && can('orders.orders.view'))
  const { data } = useAsyncData(
    () => `risk-bands:${session.workspaceId}`,
    async (): Promise<{ high_from: number; medium_from: number } | null> => {
      if (!on.value) return null
      try {
        return (await call(useApi().GET('/confirmation/summary', { params: inWorkspace() }))).data?.risk_bands ?? null
      } catch {
        return null
      }
    },
    { watch: [on, () => session.workspaceId], default: () => null, dedupe: 'defer' },
  )
  return data
}
