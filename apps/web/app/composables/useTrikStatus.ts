type StatusLevel = 'operational' | 'maintenance' | 'degraded' | 'outage'

/** Trik's own state in one word (GET /v1/status), asked when Help is opened and kept for a minute. Null: not known, so nothing is claimed. */
const overall = ref<StatusLevel | null>(null)
let askedAt = 0

export function useTrikStatus() {
  async function load() {
    if (Date.now() - askedAt < 60_000) return
    askedAt = Date.now()
    try {
      overall.value = (await call(useApi().GET('/status'), { quiet401: true })).data.overall
    } catch {
      overall.value = null
      askedAt = 0
    }
  }
  return { overall: readonly(overall), load }
}

export const STATUS_CHIP: Record<StatusLevel, 'ok' | 'info' | 'warn' | 'bad'> = { operational: 'ok', maintenance: 'info', degraded: 'warn', outage: 'bad' }
