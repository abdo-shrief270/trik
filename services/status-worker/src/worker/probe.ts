import type { State } from '../shared/status'

export interface Probe { state: State; ms: number }

/** Over this, a page that answers is "degraded" (ADR 0014 plan §3). */
export const SLOW_MS = 3000
const TIMEOUT_MS = 8000

/**
 * GETs `url` from Cloudflare's network: 2xx is up (slow over 3 s), anything else or no answer within 8 s is down.
 * A failure is tried once more after 2 s before it counts, so one bad network path isn't an outage.
 */
export async function probe(url: string, fetcher: typeof fetch = fetch, pause = (ms: number) => new Promise((r) => setTimeout(r, ms))): Promise<Probe> {
  const once = async (): Promise<Probe> => {
    const start = Date.now()
    try {
      const res = await fetcher(url, {
        headers: { 'User-Agent': 'trik-status/1 (+https://status.trikhq.cloud)', 'Cache-Control': 'no-cache' },
        signal: AbortSignal.timeout(TIMEOUT_MS),
        redirect: 'follow',
      })
      await res.body?.cancel()
      const ms = Date.now() - start
      return { state: res.ok ? (ms > SLOW_MS ? 'degraded' : 'operational') : 'outage', ms }
    } catch {
      return { state: 'outage', ms: Date.now() - start }
    }
  }
  const first = await once()
  if (first.state !== 'outage') return first
  await pause(2000)
  return once()
}

/** GETs /v1/status: its JSON, or null when it doesn't answer properly. */
export async function fetchJson(url: string, fetcher: typeof fetch = fetch): Promise<unknown> {
  try {
    const res = await fetcher(url, { headers: { Accept: 'application/json', 'User-Agent': 'trik-status/1 (+https://status.trikhq.cloud)' }, signal: AbortSignal.timeout(TIMEOUT_MS) })
    if (!res.ok) return null
    return await res.json()
  } catch {
    return null
  }
}
