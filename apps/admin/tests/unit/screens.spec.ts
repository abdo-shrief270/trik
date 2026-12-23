import { afterEach, describe, expect, it, vi } from 'vitest'
import { ref, shallowRef } from 'vue'
import { useCursorList } from '../../app/composables/useCursorList'
import { openAlerts } from '../../app/composables/useHqCounts'
import { publicStates, timelineSections } from '../../app/utils/admin'
import { replyTime } from '../../app/utils/desk'
import { priceChanges, priceForm } from '../../app/utils/plans'
import { chipOf, connectionTone } from '../../app/utils/tones'

afterEach(() => vi.unstubAllGlobals())

describe('a cursor list', () => {
  const toast = vi.fn()
  function list(fetch: (cursor?: string) => Promise<{ data: number[]; meta?: { next_cursor?: string | null } }>) {
    vi.stubGlobal('ref', ref)
    vi.stubGlobal('shallowRef', shallowRef)
    vi.stubGlobal('useI18n', () => ({ t: (k: string) => k }))
    vi.stubGlobal('useToast', () => ({ error: toast }))
    return useCursorList<number>(fetch)
  }

  it('ignores an older answer that arrives last', async () => {
    const answers: ((v: { data: number[] }) => void)[] = []
    const l = list(() => new Promise((resolve) => answers.push(resolve)))
    const [first, second] = [l.load(), l.load()]
    answers[1]!({ data: [2] })
    await second
    answers[0]!({ data: [1] })
    await first
    expect(l.items.value).toEqual([2])
    expect(l.loading.value).toBe(false)
  })

  it('adds the next page, and keeps the rows when it fails', async () => {
    let fail = false
    const l = list(async (cursor) => {
      if (fail) throw new Error('down')
      return cursor ? { data: [2], meta: { next_cursor: 'c2' } } : { data: [1], meta: { next_cursor: 'c1' } }
    })
    await l.load()
    await l.load(l.next.value!)
    expect(l.items.value).toEqual([1, 2])
    fail = true
    await l.load(l.next.value!)
    expect([l.items.value, l.failed.value, toast.mock.calls.length]).toEqual([[1, 2], false, 1])
    await l.load()
    expect([l.items.value, l.failed.value, l.loading.value]).toEqual([[], true, false])
  })
})

describe('what HQ shows', () => {
  it('counts open alerts, the failed-jobs watch included', () => {
    expect(openAlerts({})).toBe(0)
    expect(openAlerts({ alerts: [{ state: 'alert' }, { state: 'ok' }], failed_jobs_watch: { state: 'alert', total_state: 'ok' } })).toBe(2)
  })

  it('puts timeline events under today, this week, earlier this month and then month by month', () => {
    const at = (d: string) => ({ at: `2026-${d}T10:00:00Z` })
    const sections = timelineSections([at('12-23'), at('12-22'), at('12-17'), at('12-10'), at('11-30'), at('11-02'), at('10-01')], new Date('2026-12-23T12:00:00Z'))
    expect(sections.map((s) => [s.id, s.events.length])).toEqual([['today', 1], ['week', 2], ['thisMonth', 1], ['month', 2], ['month', 1]])
  })

  it("works out the public status by the API's own rule", () => {
    const now = Date.parse('2026-12-23T10:00:00Z')
    const i = (over: object) => ({ kind: 'incident', status: 'investigating', impact: 'minor', components: ['api'], resolved_at: null, ...over })
    const show = (signal: string, ...list: ReturnType<typeof i>[]) => publicStates({ api: signal }, list, ['api'], now).api
    expect(show('operational')).toBe('operational')
    expect(show('operational', i({}))).toBe('degraded')
    expect(show('outage', i({}))).toBe('outage') // an incident never makes it look better
    expect(show('operational', i({ impact: 'critical' }))).toBe('outage')
    expect(show('operational', i({ impact: 'critical', resolved_at: '2026-12-23T09:00:00Z' }))).toBe('operational')
    expect(show('outage', i({ kind: 'maintenance', status: 'in_progress' }))).toBe('maintenance')
    expect(show('operational', i({ kind: 'maintenance', status: 'scheduled', scheduled_start: '2026-12-24T10:00:00Z' }))).toBe('operational')
  })

  it('says the first reply in the unit a person would use', () => {
    expect([replyTime(20), replyTime(1080), replyTime(7200), replyTime(200_000), replyTime(null)]).toEqual([{ unit: 'min', n: 1 }, { unit: 'min', n: 18 }, { unit: 'hour', n: 2 }, { unit: 'day', n: 2 }, null])
  })

  it('never gives a chip the lime of a confirmed order', () => {
    for (const tone of ['success', 'warning', 'danger', 'info', 'indigo', 'neutral', 'trik']) expect(chipOf(tone)).not.toBe('trik')
    expect([connectionTone('active'), connectionTone('error'), connectionTone('pending'), connectionTone('uninstalled')]).toEqual(['ok', 'bad', 'warn', 'mute'])
  })
})

describe('prices in other currencies', () => {
  const prices = { SAR: { monthly_price: 14900, overage_price: 50 } }

  it('sends only what differs, and null for a currency the plan stops being sold in', () => {
    const form = priceForm(prices)
    expect(form.SAR.monthly).toBeTruthy()
    expect(priceChanges(prices, form)).toEqual({ body: {}, invalid: [] })
    expect(priceChanges(prices, { ...form, SAR: { monthly: '', overage: '' }, USD: { monthly: '39', overage: '0.10' } })).toEqual({ body: { SAR: null, USD: { monthly_price: 3900, overage_price: 10 } }, invalid: [] })
  })

  it('refuses half a price', () => {
    expect(priceChanges(prices, { ...priceForm(prices), AED: { monthly: '150', overage: '' } })).toEqual({ body: {}, invalid: ['AED'] })
  })
})
