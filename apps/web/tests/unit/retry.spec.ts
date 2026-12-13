import { describe, expect, it } from 'vitest'
import { ApiError, isTransient, toProblem, withRetry } from '../../app/utils/problem'

// /auth/me is retried on these (session store): a 429 or a network blip must not look like "signed out".
describe('withRetry', () => {
  const err = (status: number) => new ApiError(toProblem(status, null))
  const noWait = async () => {}

  it('retries rate limits, network and gateway errors, then succeeds', async () => {
    const seen: number[] = []
    let calls = 0
    const result = await withRetry(async () => {
      calls++
      if (calls < 3) throw err(calls === 1 ? 429 : 0)
      return 'me'
    }, [10, 20], async (ms) => { seen.push(ms) })
    expect(result).toBe('me')
    expect(seen).toEqual([10, 20])
  })

  it('gives up after the last delay and throws the last error', async () => {
    let calls = 0
    await expect(withRetry(async () => { calls++; throw err(503) }, [1, 1], noWait)).rejects.toMatchObject({ status: 503 })
    expect(calls).toBe(3)
  })

  it('never retries a 401, 422 or 500 (signed out, a bad request, or a bug)', async () => {
    for (const status of [401, 422, 500]) {
      let calls = 0
      await expect(withRetry(async () => { calls++; throw err(status) }, [1, 1], noWait)).rejects.toMatchObject({ status })
      expect(calls).toBe(1)
    }
  })

  it('knows which failures are transient', () => {
    expect([0, 429, 502, 503, 504].map((s) => isTransient(err(s)))).toEqual([true, true, true, true, true])
    expect([400, 401, 403, 404, 500].map((s) => isTransient(err(s)))).toEqual([false, false, false, false, false])
    expect(isTransient(new Error('x'))).toBe(false)
  })
})
