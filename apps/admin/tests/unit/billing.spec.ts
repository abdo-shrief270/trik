import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { toProblem } from '../../app/utils/admin'
import {
  BILLING_STATUSES, CREDIT_MAX, HQ_COUPON_REASONS, HQ_INVOICE_STATUSES, PAYMENT_STATUSES,
  canExtendTrial, couponBody, couponState, couponValue, emptyCoupon, hqBillingErrorKey, hqMoney, parseCode, parseCredit, parseTrialDays,
} from '../../app/utils/billing'
import { hasEasternDigits } from '../../../web/layers/ui/utils/format'

type Tree = { [k: string]: string | Tree }
const at = (tree: Tree, path: string): unknown => path.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Tree)[k] : undefined), tree)
const both = (path: string) => [ar, en].forEach((l, i) => expect(at(l as Tree, path), `${i ? 'en' : 'ar'}: ${path}`).toBeTypeOf('string'))
const plain = (text: string) => text.replace(/\u00a0/g, ' ')

describe('money in HQ', () => {
  it('shows piastres as EGP with Western digits', () => {
    expect(plain(hqMoney(2500000, 'en'))).toBe('EGP 25,000')
    expect(plain(hqMoney(25050, 'en'))).toBe('EGP 250.50')
    expect(hasEasternDigits(hqMoney(25050, 'ar'))).toBe(false)
    expect(hqMoney(null, 'en')).toBe('—')
  })

  it('turns typed EGP of credit into whole piastres, never through a float', () => {
    expect(parseCredit('250')).toBe(25000)
    expect(parseCredit('250.50')).toBe(25050)
    expect(parseCredit('19.99')).toBe(1999)
    expect(parseCredit('0.01')).toBe(1)
    expect(parseCredit('٢٥٠٫٥')).toBe(25050)
    expect(parseCredit('100,000')).toBe(CREDIT_MAX)
    for (const bad of ['', '0', '0.00', '-5', '100000.01', '1.234', 'abc', '1e2']) expect(parseCredit(bad), bad).toBeNull()
    for (const text of ['1', '19.99', '250.5', '99999.99']) expect(Number.isInteger(parseCredit(text))).toBe(true)
  })

  it('takes whole trial days from 1 to 90 and codes the API accepts', () => {
    expect(parseTrialDays('14')).toBe(14)
    expect(parseTrialDays(' ٧ ')).toBe(7)
    for (const bad of ['', '0', '91', '1.5', '-3', 'x']) expect(parseTrialDays(bad), bad).toBeNull()
    expect(parseCode(' partner20 ')).toBe('PARTNER20')
    expect(parseCode('RAMADAN_26-A')).toBe('RAMADAN_26-A')
    for (const bad of ['', 'ab', 'has space', 'كود', 'x'.repeat(41)]) expect(parseCode(bad), bad).toBeNull()
  })

  it('offers "Extend trial" only where the API would do it', () => {
    expect(canExtendTrial({ status: 'trialing' })).toBe(true)
    expect(canExtendTrial({ status: 'expired' })).toBe(true)
    expect(canExtendTrial({ status: 'active' })).toBe(false)
    expect(canExtendTrial(null)).toBe(false)
  })
})

describe('codes', () => {
  const now = Date.parse('2026-12-14T12:00:00Z')
  const form = (over = {}) => ({ ...emptyCoupon(), code: 'partner20', value: '20', reason: 'Partner deal', ...over })

  it('builds the create request', () => {
    expect(couponBody(form(), null, now)).toEqual({ ok: true, body: { code: 'PARTNER20', kind: 'percent', value: 20, duration: 'once', duration_months: null, plans: null, partner: null, expires_at: null, max_uses: null, reason: 'Partner deal' } })
    const fixed = couponBody(form({ kind: 'fixed', value: '99.99', duration: 'repeating', months: '3', maxUses: '50', plans: ['growth'], partner: ' Bosta ', expires: '2027-01-01T00:00' }), '2026-12-31T22:00:00.000Z', now)
    expect(fixed).toEqual({ ok: true, body: { code: 'PARTNER20', kind: 'fixed', value: 9999, duration: 'repeating', duration_months: 3, plans: ['growth'], partner: 'Bosta', expires_at: '2026-12-31T22:00:00.000Z', max_uses: 50, reason: 'Partner deal' } })
  })

  it('names the fields that need a look', () => {
    expect(couponBody(emptyCoupon(), null, now)).toEqual({ ok: false, fields: ['code', 'value', 'reason'] })
    expect(couponBody(form({ value: '101' }), null, now)).toEqual({ ok: false, fields: ['value'] })
    expect(couponBody(form({ value: '12.5' }), null, now)).toEqual({ ok: false, fields: ['value'] })
    expect(couponBody(form({ kind: 'fixed', value: '0' }), null, now)).toEqual({ ok: false, fields: ['value'] })
    expect(couponBody(form({ duration: 'repeating' }), null, now)).toEqual({ ok: false, fields: ['months'] })
    expect(couponBody(form({ duration: 'repeating', months: '37' }), null, now)).toEqual({ ok: false, fields: ['months'] })
    expect(couponBody(form({ maxUses: '0' }), null, now)).toEqual({ ok: false, fields: ['maxUses'] })
    expect(couponBody(form({ expires: '2026-12-01T00:00' }), '2026-11-30T22:00:00.000Z', now)).toEqual({ ok: false, fields: ['expires'] })
    expect(couponBody(form({ expires: 'nonsense' }), null, now)).toEqual({ ok: false, fields: ['expires'] })
    for (const f of ['code', 'value', 'months', 'maxUses', 'expires', 'reason']) both(`billing.coupons.invalid.${f}`)
  })

  it('says what a code takes off and whether it still works', () => {
    expect(couponValue({ kind: 'percent', value: 20 }, 'en')).toBe('20%')
    expect(plain(couponValue({ kind: 'fixed', value: 10000 }, 'en'))).toBe('EGP 100')
    expect(hasEasternDigits(couponValue({ kind: 'fixed', value: 10050 }, 'ar'))).toBe(false)
    expect(couponState({ active: true, expires_at: null, max_uses: null, used_count: 4 }, now)).toBe('active')
    expect(couponState({ active: false, expires_at: null, max_uses: null, used_count: 0 }, now)).toBe('stopped')
    expect(couponState({ active: true, expires_at: '2026-12-01T00:00:00Z', max_uses: null, used_count: 0 }, now)).toBe('expired')
    expect(couponState({ active: true, expires_at: null, max_uses: 5, used_count: 5 }, now)).toBe('usedUp')
    for (const s of ['active', 'stopped', 'expired', 'usedUp']) both(`billing.coupons.state.${s}`)
    for (const d of ['once', 'repeating', 'forever']) both(`billing.coupons.durations.${d}`)
  })
})

describe('billing refusals in HQ', () => {
  it('has Arabic and English copy for every status and reason', () => {
    for (const s of BILLING_STATUSES) both(`billing.status.${s}`)
    for (const s of HQ_INVOICE_STATUSES) both(`billing.invoiceStatus.${s}`)
    for (const s of PAYMENT_STATUSES) both(`billing.paymentStatus.${s}`)
    for (const r of HQ_COUPON_REASONS) both(`billing.errors.coupon.${r}`)
    for (const r of ['trial_ended', 'payment_overdue', 'cancelled']) both(`billing.reason.${r}`)
    both('nav.coupons')
    both('workspace.tabs.billing')
  })

  it('maps the codes it has words for, and leaves the rest to the server\'s detail', () => {
    expect(hqBillingErrorKey(toProblem(422, { code: 'coupon-invalid', reason: 'expired' }))).toBe('billing.errors.coupon.expired')
    expect(hqBillingErrorKey(toProblem(422, { code: 'coupon-invalid' }))).toBe('billing.errors.coupon.unknown')
    expect(hqBillingErrorKey(toProblem(409, { code: 'not-in-trial' }))).toBe('billing.errors.not-in-trial')
    expect(hqBillingErrorKey(toProblem(422, { code: 'validation-failed', errors: { code: ['taken'] } }))).toBe('billing.errors.code-taken')
    expect(hqBillingErrorKey(toProblem(401, { code: 'step-up-required' }))).toBe('billing.errors.step-up')
    expect(hqBillingErrorKey(toProblem(403, { code: 'forbidden' }))).toBe('billing.errors.forbidden')
    expect(hqBillingErrorKey(toProblem(422, { code: 'validation-failed', errors: { days: ['x'] } }))).toBeNull()
    expect(hqBillingErrorKey(toProblem(500, null))).toBeNull()
    for (const k of ['not-in-trial', 'code-taken', 'step-up', 'forbidden']) both(`billing.errors.${k}`)
  })
})
