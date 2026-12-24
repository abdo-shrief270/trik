import { describe, expect, it } from 'vitest'
import { ApiError, isTransient, retryAfterSeconds, toProblem, withRetry } from '../../app/utils/problem'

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

  it('hands over at once when the caller has less patience than the server asks for', async () => {
    let calls = 0
    const limited = new ApiError({ ...toProblem(429, { code: 'rate-limited', retry_after: 5 }) })
    await expect(withRetry(async () => { calls++; throw limited }, [1, 1], noWait, 2000)).rejects.toBe(limited)
    expect(calls).toBe(1)
  })

  it('waits as long as the server says (Retry-After) when that is soon, and gives up at once when it is not', async () => {
    const limited = (retryAfter: number) => new ApiError({ ...toProblem(429, { code: 'rate-limited', retry_after: retryAfter }) })
    const seen: number[] = []
    let calls = 0
    expect(await withRetry(async () => {
      calls++
      if (calls === 1) throw limited(3)
      return 'sent'
    }, [10, 20], async (ms) => { seen.push(ms) })).toBe('sent')
    expect(seen).toEqual([3000])

    calls = 0
    await expect(withRetry(async () => { calls++; throw limited(42) }, [10, 20], async (ms) => { seen.push(ms) }))
      .rejects.toMatchObject({ status: 429, problem: { retryAfter: 42 } })
    expect(calls).toBe(1)
    expect(seen).toEqual([3000])
  })

  it('reads retry_after from the problem, and Retry-After values as the header carries them', () => {
    expect(toProblem(429, { code: 'rate-limited', retry_after: 42 }).retryAfter).toBe(42)
    expect(toProblem(429, { code: 'rate-limited' }).retryAfter).toBeUndefined()
    expect([retryAfterSeconds('30'), retryAfterSeconds(' 7 '), retryAfterSeconds(1.2), retryAfterSeconds('Wed, 21 Oct 2026 07:28:00 GMT'), retryAfterSeconds(null), retryAfterSeconds(-1)])
      .toEqual([30, 7, 2, undefined, undefined, undefined])
  })

  it('knows which failures are transient', () => {
    expect([0, 429, 502, 503, 504].map((s) => isTransient(err(s)))).toEqual([true, true, true, true, true])
    expect([400, 401, 403, 404, 500].map((s) => isTransient(err(s)))).toEqual([false, false, false, false, false])
    expect(isTransient(new Error('x'))).toBe(false)
  })
})
