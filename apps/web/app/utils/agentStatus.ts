/**
 * Pure logic of the agent's own status (#86): the heartbeat that keeps an online agent online, and how each status
 * looks. Tested in tests/unit/agentStatus.spec.ts.
 */
export type AgentStatus = 'online' | 'away' | 'offline'
export const AGENT_STATUSES: readonly AgentStatus[] = ['online', 'away', 'offline']
export const isAgentStatus = (v: unknown): v is AgentStatus => typeof v === 'string' && (AGENT_STATUSES as readonly string[]).includes(v)

/**
 * The dot of each status. Online is the success green, never lime (lime only means "confirmed"); away is amber;
 * offline is a hollow grey ring, so the three differ by shape as well as by colour.
 */
export const AGENT_DOT: Record<AgentStatus, string> = {
  online: 'bg-success',
  away: 'bg-warning',
  offline: 'border-2 border-muted',
}

/**
 * The heartbeat of one browser tab: `send()` at once when it starts, then every `every` ms (about a minute) while
 * the app is visible. Nothing while the tab is hidden or after `stop()` (sign-out, no inbox, another workspace).
 * Coming back sends one at once, unless one went out less than `minGap` ago (switching tabs quickly must not
 * flood the API: it allows 20 a minute).
 */
export function createAgentHeartbeat(send: () => unknown, opts: { every?: number; minGap?: number; now?: () => number } = {}) {
  const every = opts.every ?? 60_000
  const minGap = opts.minGap ?? 15_000
  const now = opts.now ?? (() => Date.now())
  let active = false
  let visible = true
  let last: number | null = null
  let timer: ReturnType<typeof setInterval> | undefined
  let soon: ReturnType<typeof setTimeout> | undefined

  const beat = () => {
    last = now()
    send()
  }
  function halt() {
    clearInterval(timer)
    clearTimeout(soon)
    timer = undefined
    soon = undefined
  }
  function run() {
    halt()
    if (!active || !visible) return
    const wait = last === null ? 0 : Math.max(0, minGap - (now() - last))
    const begin = () => {
      soon = undefined
      beat()
      timer = setInterval(beat, every)
    }
    if (wait === 0) begin()
    else soon = setTimeout(begin, wait)
  }
  return {
    /** Starts (or restarts, e.g. for another workspace: the first beat goes out at once). */
    start() {
      active = true
      last = null
      run()
    },
    stop() {
      active = false
      halt()
    },
    setVisible(value: boolean) {
      if (value === visible) return
      visible = value
      run()
    },
    get running() {
      return active && visible
    },
  }
}
