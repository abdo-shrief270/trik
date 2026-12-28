import { describe, expect, it } from 'vitest'
import { callReasons, withoutOrder, boardFiltersFrom, boardFiltersOf, boardFiltersTo, boardQuery, boardViewFilters, eligibleFor, emptyFilters, eventView, summarizeBulk, waiting, confirmBlock, countsWithPinned, eventLook, splitForConfirm, withPinned, BULK_MAX, inChunks } from '../../layers/confirmations/utils/board'

describe('boardQuery', () => {
  it('sends only what is set, amounts in minor units', () => {
    expect(boardQuery(emptyFilters())).toEqual({ stage: 'new' })
    expect(boardQuery({ ...emptyFilters('needs_call'), owner: 'me', governorate: ['C', 'GZ'], risk: ['high'], minTotal: '500', maxTotal: '3,500', from: '2026-11-01', to: '2026-11-28' })).toEqual({
      stage: 'needs_call', owner: 'me', governorate: 'C,GZ', risk: 'high', min_total: 50000, max_total: 350000, placed_from: '2026-11-01', placed_to: '2026-11-28',
    })
  })

  it('drops impossible or malformed values instead of sending them', () => {
    expect(boardQuery({ ...emptyFilters(), minTotal: '1000', maxTotal: '10' })).toEqual({ stage: 'new', min_total: 100000 })
    expect(boardQuery({ ...emptyFilters(), minTotal: 'abc' })).toEqual({ stage: 'new' })
  })

})

describe('the days of a filter are the shop\'s days', () => {
  it('sends plain days, which the API reads as whole days there', () => {
    expect(boardQuery({ ...emptyFilters(), from: '2026-12-23', to: '2026-12-23' })).toEqual({ stage: 'new', placed_from: '2026-12-23', placed_to: '2026-12-23' })
  })
  it('reads amounts in the shop\'s currency: three decimals in Kuwait', () => {
    expect(boardQuery({ ...emptyFilters(), minTotal: '1.250', maxTotal: '٢٠ KWD' }, 'KWD')).toEqual({ stage: 'new', min_total: 1250, max_total: 20000 })
  })
})

describe('the city', () => {
  it('goes out as the summary names it, a Gulf region too, and never as anything else', () => {
    const ask = (gov: string) => boardQuery(boardFiltersFrom({ gov })).governorate
    expect(['C', 'ALX,SA-01', 'AE-DU,none'].map(ask)).toEqual(['C', 'ALX,SA-01', 'AE-DU,none'])
    expect(['', 'cairo', 'SA-', 'C;1', 'cairo,GZ'].map(ask)).toEqual([undefined, undefined, undefined, undefined, 'GZ'])
  })
})

describe('risk bands', () => {
  it('go out as they are, any of them; all three leave out the orders without a score', () => {
    const ask = (risk: ('high' | 'medium' | 'low')[]) => boardQuery({ ...emptyFilters(), risk })
    expect(ask(['low', 'high'])).toEqual({ stage: 'new', risk: 'high,low' })
    expect(ask(['high', 'medium', 'low'])).toEqual({ stage: 'new', risk: 'high,medium,low' })
    expect(ask([])).toEqual({ stage: 'new' })
  })
})

describe('waiting', () => {
  it('reads like the board design and escalates its tone', () => {
    expect(waiting(12 * 60)).toEqual({ parts: [{ n: 12, unit: 'm' }], tone: 'muted' })
    expect(waiting(3 * 3600 + 40 * 60)).toEqual({ parts: [{ n: 3, unit: 'h' }, { n: 40, unit: 'm' }], tone: 'warning' })
    expect(waiting(7 * 3600)).toEqual({ parts: [{ n: 7, unit: 'h' }], tone: 'danger' })
    expect(waiting(2 * 86400 + 3 * 3600)).toEqual({ parts: [{ n: 2, unit: 'd' }, { n: 3, unit: 'h' }], tone: 'danger' })
    expect(waiting(null).parts).toEqual([{ n: 0, unit: 'm' }])
  })
})

describe('bulk', () => {
  it('summarises per-order results', () => {
    expect(summarizeBulk([
      { result: 'ok' }, { result: 'sent' }, { result: 'skipped' }, { result: 'not_found' },
      { result: 'error', code: 'address-needs-fix' }, { result: 'error', code: 'address-needs-fix' }, { result: 'error' },
    ])).toEqual({ done: 2, skipped: 1, notFound: 1, errors: { 'address-needs-fix': 2, unknown: 1 } })
  })

  it('knows which actions make sense per stage', () => {
    expect(eligibleFor('confirm', 'new')).toBe(true)
    expect(eligibleFor('confirm', 'confirmed')).toBe(false)
    expect(eligibleFor('cancel', 'confirmed')).toBe(true)
    expect(eligibleFor('remind', 'cancelled')).toBe(false)
    expect([eligibleFor('call', 'new'), eligibleFor('call', 'awaiting_customer'), eligibleFor('call', 'needs_call'), eligibleFor('call', 'confirmed')]).toEqual([true, true, false, false])
    expect(summarizeBulk([{ result: 'queued' }]).done).toBe(1)
  })
})

describe('eventView owner', () => {
  it('names an owner change', () => expect(eventView({ type: 'owner_changed', data: { to: 'x' } }).key).toBe('board.event.owner_changed'))
})

describe('eventView', () => {
  it('says when money came in that nobody expected', () => {
    for (const type of ['payment_on_closed_link', 'payment_mismatch']) {
      expect(eventView({ type })).toEqual({ key: `board.event.${type}`, params: {} })
      expect(eventLook(type).tone).toBe('danger')
    }
  })

  it('labels timeline events', () => {
    expect(eventView({ type: 'status_changed', data: { from: 'new', to: 'confirmed' } })).toEqual({ key: 'board.event.status_changed', params: { from: 'new', to: 'confirmed' } })
    expect(eventView({ type: 'address_flagged' }).key).toBe('board.event.address_flagged')
    expect(eventView({ type: 'something_new' }).key).toBe('board.event.other')
  })
})

describe('optimistic confirm or cancel of one order', () => {
  const rows = [{ id: 'a' }, { id: 'b' }, { id: 'c' }]
  it('takes the row out and moves the stage counts at once', () => {
    const out = withoutOrder(rows, { new: 3, confirmed: 10 }, 'b', 'new', 'confirmed')
    expect(out.rows.map((o) => o.id)).toEqual(['a', 'c'])
    expect(out.counts).toEqual({ new: 2, confirmed: 11 })
    expect(out.index).toBe(1)
  })

  it('never counts below zero, and leaves everything alone for an order that is not listed', () => {
    expect(withoutOrder(rows, { new: 0 }, 'a', 'new', 'cancelled').counts).toEqual({ new: 0, cancelled: 1 })
    const same = withoutOrder(rows, { new: 3 }, 'zz', 'new', 'confirmed')
    expect(same.rows).toEqual(rows)
    expect(same.counts).toEqual({ new: 3 })
    expect(same.index).toBe(-1)
  })
})

describe('confirming from the board (W8, M6)', () => {
  const o = (id: string, over = {}) => ({ id, status: 'confirming', next_action: 'confirm', ...over })
  it('splits a selection by what stops it, as the API would refuse it', () => {
    const list = [o('ok'), o('change', { change_request: { status: 'pending' }, hold: {} }), o('held', { hold: { reason: 'risk_hold' } }), o('deposit', { deposit: { status: 'requested' } }), o('paid', { deposit: { status: 'paid' } }), o('address', { next_action: 'fix_address' }), o('gone', { status: 'shipped' })]
    const s = splitForConfirm(list)
    expect([s.ok, s.change, s.held, s.deposit, s.address].map((l) => l.map((x) => x.id))).toEqual([['ok', 'paid'], ['change'], ['held'], ['deposit'], ['address']])
    expect(confirmBlock(null)).toBe('closed')
  })
  it('keeps a confirmed row in its place until its chip was read, and moves the count with it', () => {
    const pinned = new Map([['b', { row: { id: 'b' }, index: 1 }]])
    expect(withPinned([{ id: 'a' }, { id: 'c' }], pinned).map((x) => x.id)).toEqual(['a', 'b', 'c'])
    // a refresh that still holds it does not draw it twice; a list that got shorter keeps it at the end
    expect(withPinned([{ id: 'a' }, { id: 'b' }], pinned).map((x) => x.id)).toEqual(['a', 'b'])
    expect(withPinned([], pinned).map((x) => x.id)).toEqual(['b'])
    expect(countsWithPinned({ new: 22, confirmed: 62 }, 'new', 1)).toEqual({ new: 23, confirmed: 61 })
  })
  it('gives each event an icon that says what it was', () => {
    expect(eventLook('delivery_status', { status: 'failed_attempt' })).toEqual({ icon: 'truck', tone: 'danger' })
    expect(eventLook('status_changed', { to: 'confirmed' })).toEqual({ icon: 'check', tone: 'success' })
    expect(eventLook('something_new')).toEqual({ icon: 'edit', tone: 'neutral' })
  })
})

describe('bulk requests', () => {
  it('go out a hundred orders at a time, none left out', () => {
    const ids = Array.from({ length: 230 }, (_, i) => String(i))
    const batches = inChunks(ids, BULK_MAX)
    expect(batches.map((b) => b.length)).toEqual([100, 100, 30])
    expect(batches.flat()).toEqual(ids)
    expect(inChunks([], BULK_MAX)).toEqual([])
  })
})

describe('the call queue\'s reasons', () => {
  it('counts each, known ones first, and everything unknown under one "other"', () => {
    expect(callReasons({ mystery: 2, no_reply: 5, strange: 1, risk_call: 0 })).toEqual([{ key: 'no_reply', codes: ['no_reply'], count: 5 }, { key: 'other', codes: ['mystery', 'strange'], count: 3 }])
    expect(callReasons(null)).toEqual([])
  })
})

describe('the board in its address', () => {
  it('keeps every filter, and Back or a shared link opens the same list', () => {
    const f = { ...emptyFilters('awaiting_customer'), owner: 'me' as const, governorate: ['C', 'none'], risk: ['high', 'low'] as ('high' | 'low')[], minTotal: '500', maxTotal: '٢٠٠٠', from: '2026-12-01', to: '2026-12-27' }
    expect(boardFiltersFrom(boardFiltersTo(f))).toEqual(f)
    expect(boardFiltersTo(emptyFilters())).toEqual({ stage: 'new' })
  })
  it('a link from before opens its stage; anything malformed is left out', () => {
    expect(boardFiltersFrom({ stage: 'needs_call' })).toEqual(emptyFilters('needs_call'))
    expect(boardFiltersFrom({ stage: 'x', owner: 'someone', gov: 'C\' or 1=1', risk: 'lowest', from: '2026-12-27', to: '2026-12-01', min: ['1'] })).toEqual(emptyFilters())
  })
  it('a link from before with one city, one band and two dates opens the same list', () => {
    expect(boardQuery(boardFiltersFrom({ stage: 'new', gov: 'C', risk: 'high', from: '2026-12-01', to: '2026-12-02' }))).toEqual({ stage: 'new', governorate: 'C', risk: 'high', placed_from: '2026-12-01', placed_to: '2026-12-02' })
  })
  it('a saved view keeps "today" as today, and its amounts come back as they are typed', () => {
    const f = { ...emptyFilters('needs_call'), governorate: ['GZ'], minTotal: '12.5', from: '2026-12-27', to: '2026-12-27' }
    const saved = boardViewFilters(f, '2026-12-27', 'EGP')
    expect(saved).toEqual({ stage: 'needs_call', governorate: 'GZ', min_total: 1250, placed: 'today' })
    expect(boardFiltersOf(saved, 'EGP')).toEqual({ ...f, minTotal: '12.50', placed: 'today', from: null, to: null })
    // another day's dates stay those dates
    expect(boardViewFilters(f, '2026-12-28', 'EGP')).toMatchObject({ placed: 'yesterday' })
    expect(boardViewFilters(f, '2027-01-05', 'EGP')).toMatchObject({ placed_from: '2026-12-27', placed_to: '2026-12-27' })
  })
})
