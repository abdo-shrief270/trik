import { describe, expect, it } from 'vitest'
import { addressConfidence, addressRequestErrorKey, addressRequestState, applyParsed, districtOptions, matchDistrict } from '../../layers/orders/utils/address'
import { emptyAddress } from '../../layers/orders/utils/orders'
import { CALL_REASONS, RUN_OUTCOMES, RUN_STATUSES, eventView, isCallReason } from '../../layers/confirmations/utils/board'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const at = (o: unknown, path: string) => path.split('.').reduce<unknown>((n, k) => (n as Record<string, unknown> | undefined)?.[k], o)

describe('address confidence', () => {
  it('is hidden until the address is scored', () => {
    expect(addressConfidence(null)).toBeNull()
    expect(addressConfidence({})).toBeNull()
    expect(addressConfidence({ confidence: null, check: null })).toBeNull()
  })

  it('reads the level against the workspace line', () => {
    expect(addressConfidence({ confidence: 45, check: { confidence: 45, low: true, low_below: 60 } })).toMatchObject({ score: 45, level: 'low', lowBelow: 60 })
    expect(addressConfidence({ confidence: 65, check: { low: false, low_below: 60 } })?.level).toBe('fair')
    expect(addressConfidence({ confidence: 92 })?.level).toBe('good')
    // a stricter line: 65 is low for this seller
    expect(addressConfidence({ confidence: 65, check: { low_below: 70 } })?.level).toBe('low')
    // the check alone (the paste box) is enough
    expect(addressConfidence({ check: { confidence: 30 } })).toMatchObject({ score: 30, level: 'low' })
  })

  it('lists the reasons by how much they moved the score', () => {
    const c = addressConfidence({ confidence: 50, check: { reasons: [{ code: 'landmark', points: 5 }, { code: 'governorate_conflict', points: -30 }, { code: 'street_present', points: 20 }, { code: 'noop', points: 0 }] } })
    expect(c?.reasons.map((r) => r.code)).toEqual(['governorate_conflict', 'street_present', 'landmark'])
  })
})

describe('paste an address', () => {
  it('fills only the empty fields, keeps what was typed and the pasted text as written', () => {
    const form = { ...emptyAddress(), governorate: 'GZ', landmark: 'جنب الصيدلية' }
    const out = applyParsed(form, { suggestion: { governorate: 'C', area: 'مدينة نصر', street: 'عباس العقاد', building: '12', floor: null, landmark: 'x' } }, ' 12 عباس العقاد مدينة نصر ')
    expect(out.form).toEqual({ ...form, raw: '12 عباس العقاد مدينة نصر', area: 'مدينة نصر', street: 'عباس العقاد', building: '12' })
    expect(out.filled).toEqual(['area', 'street', 'building'])
    expect(out.skipped).toEqual(['governorate', 'landmark'])
  })

  it('"Replace all" overwrites typed fields too', () => {
    const form = { ...emptyAddress(), governorate: 'GZ' }
    const out = applyParsed(form, { suggestion: { governorate: 'C', area: 'مدينة نصر' } }, 'x', true)
    expect(out.form.governorate).toBe('C')
    expect(out.filled).toEqual(['governorate', 'area'])
    expect(out.skipped).toEqual([])
  })

  it('reports nothing filled when the text could not be read', () => {
    const form = { ...emptyAddress(), street: 'x' }
    expect(applyParsed(form, { suggestion: {} }, 'هنا').filled).toEqual([])
    expect(applyParsed(form, null, 'هنا').form.street).toBe('x')
  })
})

describe('district picker', () => {
  const districts = [{ code: 'C.nasr-city', governorate: 'C', name_ar: 'مدينة نصر', name_en: 'Nasr City' }, { code: 'C.maadi', governorate: 'C', name_ar: 'المعادي', name_en: 'Maadi' }, { code: 'C.dup', governorate: 'C', name_ar: 'المعادي', name_en: 'Maadi 2' }]

  it('offers each district once, named in the UI language, saved in Arabic', () => {
    expect(districtOptions(districts, 'en')).toEqual([{ value: 'المعادي', label: 'Maadi' }, { value: 'مدينة نصر', label: 'Nasr City' }])
    expect(districtOptions(districts, 'ar').map((o) => o.label)).toEqual(['المعادي', 'مدينة نصر'])
  })

  it('recognises an area already on the order, in either language', () => {
    expect(matchDistrict(' مدينة نصر ', districts)?.code).toBe('C.nasr-city')
    expect(matchDistrict('nasr city', districts)?.code).toBe('C.nasr-city')
    expect(matchDistrict('عزبة النخل', districts)).toBeNull()
    expect(matchDistrict('', districts)).toBeNull()
  })
})

describe('ask for address: errors', () => {
  it('maps each refusal to its own clear message', () => {
    expect(addressRequestErrorKey({ status: 409, code: 'window-closed' })).toBe('orders.ask.errors.window-closed')
    expect(addressRequestErrorKey({ status: 409, code: 'order-not-pending' })).toBe('orders.ask.errors.order-not-pending')
    expect(addressRequestErrorKey({ status: 409, code: 'no-number' })).toBe('orders.ask.errors.no-number')
    expect(addressRequestErrorKey({ status: 409, code: 'address-request-busy' })).toBe('orders.ask.errors.address-request-busy')
    expect(addressRequestErrorKey({ status: 409, code: 'conflict' })).toBe('orders.ask.errors.order-not-pending')
    expect(addressRequestErrorKey({ status: 403, code: 'forbidden' })).toBe('orders.ask.errors.forbidden')
    expect(addressRequestErrorKey({ status: 429, code: 'rate-limited' })).toBe('orders.ask.errors.rate-limited')
  })

  it('leaves the rest to the general messages', () => {
    expect(addressRequestErrorKey({ status: 403, code: 'email-not-verified' })).toBeNull()
    expect(addressRequestErrorKey({ status: 0, code: 'network' })).toBeNull()
    expect(addressRequestErrorKey({ status: 500, code: 'server-error' })).toBeNull()
    expect(addressRequestErrorKey({ status: 404, code: 'not-found' })).toBeNull()
  })

  it('has every message in both languages', () => {
    for (const code of ['window-closed', 'order-not-pending', 'no-number', 'address-request-busy', 'forbidden', 'rate-limited']) {
      expect(at(en, `orders.ask.errors.${code}`), code).toBeTruthy()
      expect(at(ar, `orders.ask.errors.${code}`), code).toBeTruthy()
    }
  })
})

describe('ask for address: where the request stands', () => {
  it('says so, and only offers to ask again once it is over', () => {
    expect(addressRequestState(null)).toBeNull()
    expect(addressRequestState({ status: 'awaiting', replies: 0 })).toMatchObject({ key: 'orders.ask.state.awaiting', open: true })
    expect(addressRequestState({ status: 'awaiting', replies: 1 })).toMatchObject({ key: 'orders.ask.state.followUp', open: true })
    expect(addressRequestState({ status: 'completed', outcome: 'captured' })).toMatchObject({ key: 'orders.ask.state.captured', tone: 'success', open: false })
    expect(addressRequestState({ status: 'completed', outcome: 'fixed_by_agent' })?.key).toBe('orders.ask.state.fixedByAgent')
    expect(addressRequestState({ status: 'escalated', outcome: 'address_no_reply' })).toMatchObject({ key: 'orders.ask.state.noReply', tone: 'warning' })
    expect(addressRequestState({ status: 'escalated', outcome: 'address_unclear' })?.key).toBe('orders.ask.state.unclear')
    expect(addressRequestState({ status: 'cancelled' })?.key).toBe('orders.ask.state.cancelled')
  })

  it('has every state in both languages', () => {
    for (const r of [{ status: 'awaiting' }, { status: 'awaiting', replies: 1 }, { status: 'completed' }, { status: 'completed', outcome: 'fixed_by_agent' }, { status: 'escalated' }, { status: 'escalated', outcome: 'address_no_reply' }, { status: 'cancelled' }]) {
      const key = addressRequestState(r)!.key
      expect(at(en, key), key).toBeTruthy()
      expect(at(ar, key), key).toBeTruthy()
    }
  })
})

describe('address capture labels (no raw codes on the board or the timeline)', () => {
  it('names the timeline events', () => {
    for (const type of ['address_requested', 'address_reply', 'address_captured']) {
      const key = eventView({ type }).key
      expect(key).toBe(`board.event.${type}`)
      expect(at(en, key), key).toBeTruthy()
      expect(at(ar, key), key).toBeTruthy()
    }
    expect(eventView({ type: 'something_new' }).key).toBe('board.event.other')
  })

  it('names every call reason, run status and outcome in both languages', () => {
    expect(isCallReason('address_unclear')).toBe(true)
    expect(isCallReason('address_no_reply')).toBe(true)
    expect(isCallReason('made_up')).toBe(false)
    for (const locale of [en, ar]) {
      for (const r of CALL_REASONS) expect(at(locale, `board.callReason.${r}`), r).toBeTruthy()
      for (const s of RUN_STATUSES) expect(at(locale, `board.run.statusName.${s}`), s).toBeTruthy()
      for (const o of RUN_OUTCOMES) expect(at(locale, `board.run.outcomeName.${o}`), o).toBeTruthy()
    }
    expect(RUN_STATUSES).toContain('awaiting_address')
    expect(RUN_OUTCOMES).toContain('address_requested')
  })
})
