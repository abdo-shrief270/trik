/**
 * The signed-in person's own status in the current workspace (#86): online, away or offline. Only online agents get
 * conversations from the automatic assignment.
 *
 * `useAgentPresence(on)` (called once, by the app shell) sends the heartbeat about once a minute while the app is
 * visible and the person can answer conversations; it stops when the tab is hidden, on sign-out and when the shell
 * goes away. The heartbeat's answer is where the status comes from (it also brings back someone the server marked
 * away on its own). `useAgentStatus()` reads it anywhere and changes it.
 */
import { createAgentHeartbeat, isAgentStatus, type AgentStatus } from '../utils/agentStatus'

const status = ref<AgentStatus | null>(null)
const source = ref<'manual' | 'auto' | null>(null)
const available = ref(false)
const saving = ref(false)

export function useAgentStatus() {
  async function set(next: AgentStatus): Promise<void> {
    if (saving.value) return
    saving.value = true
    try {
      const res = await call(useApi().PUT('/team/agents/me/status', { params: inWorkspace(), body: { status: next } }))
      status.value = res.data?.status ?? next
      source.value = res.data?.status_source ?? 'manual'
    } finally {
      saving.value = false
    }
  }
  return { status: readonly(status), source: readonly(source), available: readonly(available), saving: readonly(saving), set }
}

export function useAgentPresence(on: Ref<boolean>, onAutoOffline?: () => void) {
  const session = useSessionStore()

  async function beat() {
    const workspace = session.workspaceId
    if (!workspace || !session.user) return
    try {
      const res = await call(useApi().POST('/team/agents/me/heartbeat', { params: { header: { 'X-Workspace-Id': workspace } } }), { quiet401: true })
      if (workspace !== session.workspaceId || !isAgentStatus(res.data?.status)) return
      // the server set an online agent offline (an hour after auto-away): a heartbeat never brings that back, so say it once
      if (status.value === 'online' && res.data.status === 'offline' && res.data.status_source === 'auto') onAutoOffline?.()
      status.value = res.data.status
      source.value = res.data.status_source
      available.value = true
    } catch (e) {
      // signed out, no longer allowed, or the inbox is off here: stop asking. Anything else (offline, 429, 5xx): the next beat tries again.
      if (e instanceof ApiError && [401, 403, 404].includes(e.status)) {
        heartbeat.stop()
        available.value = false
      }
    }
  }
  const heartbeat = createAgentHeartbeat(() => void beat())
  const onVisibility = () => heartbeat.setVisible(document.visibilityState === 'visible')

  watch(
    [on, () => session.user?.id ?? null, () => session.workspaceId],
    ([enabled, user, workspace]) => {
      status.value = null
      source.value = null
      available.value = false
      if (enabled && user && workspace) heartbeat.start()
      else heartbeat.stop()
    },
    { immediate: true },
  )
  onMounted(() => {
    onVisibility()
    document.addEventListener('visibilitychange', onVisibility)
  })
  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibility)
    heartbeat.stop()
  })

  // an admin changed this person's status, or the server marked them away
  onRealtime((e) => {
    if (e.type === 'agent.status_changed' && e.user_id === session.user?.id && available.value) {
      status.value = e.status
      source.value = e.source
    }
  })
}
