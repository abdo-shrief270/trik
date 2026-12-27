import type { components } from '~/types/api'

export type Team = components['schemas']['Team']

const state = () => ({
  teams: useState<Team[]>('teams', () => []),
  owner: useState<string | null>('teams-ws', () => null),
  loaded: useState<boolean>('teams-loaded', () => false),
})
const ws = () => useSessionStore().workspaceId

/** Reads the teams again, for every screen that shows them (useLiveData does when one changed). */
export async function reloadTeams() {
  const { teams, owner, loaded } = state()
  const workspace = ws()
  try {
    const data = (await call(useApi().GET('/team/teams', { params: inWorkspace() }))).data ?? []
    if (workspace === ws()) {
      teams.value = [...data].sort((a, b) => a.name.localeCompare(b.name))
      owner.value = workspace
    }
  } catch (e) {
    // not allowed to see teams, or the inbox is off here: no team controls (no answer at all: those that are known stay)
    if (workspace === ws() && !(owner.value === workspace && isTransient(e))) {
      teams.value = []
      owner.value = workspace
    }
  } finally {
    if (workspace === ws()) loaded.value = true
  }
}

/**
 * The workspace's teams (#84), shared by the inbox (filter, "move to a team") and Settings › Team & hours. Needs
 * `workspace.teams.view`: without it (or where the inbox is off) the list stays empty and the team controls hide.
 */
export function useTeams() {
  const { teams, owner, loaded } = state()
  watch(ws, (id) => {
    if (!id || owner.value === id) return
    teams.value = []
    loaded.value = false
    void reloadTeams()
  }, { immediate: true })
  const nameOf = (id?: string | null) => (id ? teams.value.find((x) => x.id === id)?.name ?? null : null)
  return { teams, loaded, reload: reloadTeams, nameOf }
}

/** A clock for labels that count minutes ("Due in 4 min"): one timer for every row, ticking twice a minute. */
const tick = ref(Date.now())
let tickUsers = 0
let tickTimer: ReturnType<typeof setInterval> | undefined
export function useMinuteClock() {
  onMounted(() => {
    tick.value = Date.now()
    if (tickUsers++ === 0) tickTimer = setInterval(() => (tick.value = Date.now()), 30_000)
  })
  onBeforeUnmount(() => {
    if (--tickUsers === 0) clearInterval(tickTimer)
  })
  return readonly(tick)
}
