/**
 * The small numbers beside the menu's entries: workspaces, open tickets, open alerts, scheduled releases. Read when HQ opens
 * and again when one of them changed (useHqLive), not on a timer (every admin request is a row in the audit log; the alerts'
 * reads by the clock are one a quarter of an hour). The
 * pages that load the same facts put the fresh number here (`set`). One that could not be read is simply not shown.
 */
export function useHqCounts() {
  const counts = useState<Partial<Record<HqCountKey, number>>>('hq-counts', () => ({}))
  const session = useAdminSession()
  function set(key: HqCountKey, n: number) {
    if (counts.value[key] !== n) counts.value = { ...counts.value, [key]: n }
  }
  async function load(only?: readonly HqCountKey[]) {
    const api = useAdminApi()
    const read = async (permission: string, key: HqCountKey, run: () => Promise<number>) => {
      if (!session.can(permission) || (only && !only.includes(key))) return
      try { set(key, await run()) } catch { /* no number, and nothing else depends on it */ }
    }
    await Promise.all([
      read('platform.workspaces.view', 'workspaces', async () => (await adminCall(() => api.GET('/admin/overview', { params: { query: { days: 7 } } }))).data.workspaces),
      read('platform.desk.view', 'desk', async () => (await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { view: 'open', per_page: 1 } } }))).meta.counts.open),
      read('platform.maintenance.manage', 'alerts', async () => openAlerts((await adminCall(() => api.GET('/admin/health'))).data)),
      read('platform.workspaces.view', 'releases', async () => (await adminCall(() => api.GET('/admin/features/releases'))).data.releases.filter((r) => r.status === 'scheduled' || r.status === 'held').length),
    ])
  }
  return { counts, set, load, clear: () => (counts.value = {}) }
}

/** Alerts that are open now, the failed-jobs watch included. */
export function openAlerts(health: { alerts?: readonly { state: string }[] | null; failed_jobs_watch?: { state: string; total_state: string } | null }): number {
  const watch = health.failed_jobs_watch
  return (health.alerts ?? []).filter((a) => a.state === 'alert').length + (watch?.state === 'alert' ? 1 : 0) + (watch?.total_state === 'alert' ? 1 : 0)
}
