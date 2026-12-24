import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { settingsNav, settingsSection } from '../../app/utils/shell'
import { toProblem } from '../../app/utils/problem'
import {
  ACCESS_REASONS, BILLING_ERROR_CODES, COUPON_REASONS, EXPORT_STATUSES, INVOICE_KINDS, INVOICE_LINE_TYPES, INVOICE_STATUSES, SUBSCRIPTION_STATUSES,
  accessNotice, annualDiscount, annualSaving, billingErrorKey, billingRequiredReason, canChoose, cancelDate, chartTop, contactBody, contactForm, couponLine,
  exportPending, exportStatus, fileSize, forgetCheckout, isCouponProblem, isFakeCheckout, mayOrganisationBilling, money, payable, planChange, planLabel, planPrice,
  rememberCheckout, safeCheckoutUrl, statusLine, subscriptionBody, taxPercent, usageBars, usageMeter, canCancel, overageBody, planDifferences, type Plan, type Subscription,
} from '../../layers/billing/utils/billing'
import { campaignError } from '../../layers/campaigns/utils/campaigns'
import { attemptKeys } from '../../layers/orders/utils/ops'
import { hasEasternDigits } from '../../layers/ui/utils/format'
import { minorUnitsToInput, parseMinorUnits } from '../../layers/ui/utils/money'

type Tree = { [k: string]: string | Tree }
const at = (tree: Tree, path: string): unknown => path.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Tree)[k] : undefined), tree)
/** Intl puts a no-break space between the currency code and the amount. */
const plain = (text: string) => text.replace(/\u00a0/g, ' ')
const both = (path: string) => [ar, en].forEach((l, i) => expect(at(l as Tree, path), `${i ? 'en' : 'ar'}: ${path}`).toBeTypeOf('string'))

const plan = (key: string, monthly: number, over: Partial<Plan> = {}): Plan => ({
  key, name: key[0]!.toUpperCase() + key.slice(1), currency: 'EGP', monthly_price: monthly, annual_price: Math.floor((monthly * 12 * 85) / 100),
  annual_discount_percent: 15, included_orders: 300, overage_price: 150, seats: 1, numbers: 1, daily_broadcast_limit: 10_000,
  names: { ar: key, en: key[0]!.toUpperCase() + key.slice(1) }, ...over,
})
const STARTER = plan('starter', 49900)

describe('billing: plan names', () => {
  it('names a plan in the reader\'s language, falling back to its name', () => {
    const p = plan('growth', 149900, { names: { ar: 'النمو', en: 'Growth' } })
    expect(planLabel(p, 'ar')).toBe('النمو')
    expect(planLabel(p, 'en')).toBe('Growth')
    expect(planLabel({ ...p, names: { ar: ' ', en: 'Growth' } }, 'ar')).toBe('Growth')
    expect(typeof ar.billing.plans.broadcast).toBe('string')
    expect(typeof en.billing.plans.broadcast).toBe('string')
  })
})
const GROWTH = plan('growth', 149900)
const PRO = plan('pro', 399900)
const sub = (over: Partial<Subscription> = {}): Subscription => ({
  status: 'active', plan: GROWTH, interval: 'month', plan_chosen: true,
  access: { state: 'full', reason: null, grace_ends_at: null },
  trial: null, period: { start: '2026-12-01T00:00:00Z', end: '2027-01-01T00:00:00Z' }, term_ends_at: '2027-01-01T00:00:00Z',
  cancel_at_period_end: false, cancelled_at: null, ended_at: null, past_due_since: null, pending_change: null, coupon: null,
  credit_balance: 0, open_invoice: null, payment_method: null, ...over,
})

describe('money', () => {
  it('shows piastres as EGP with Western digits in both languages', () => {
    expect(plain(money(149900, 'en'))).toBe('EGP 1,499')
    expect(plain(money(150, 'en'))).toBe('EGP 1.50')
    expect(plain(money(75, 'en'))).toBe('EGP 0.75')
    expect(money(-10000, 'en')).toContain('100')
    for (const amount of [0, 75, 150, 49900, 4078980, 1_000_000_00]) {
      expect(hasEasternDigits(money(amount, 'ar'))).toBe(false)
      expect(money(amount, 'ar')).toMatch(/\d/)
    }
    expect(money(null, 'ar')).toBe('—')
    expect(money(undefined, 'en')).toBe('—')
  })

  it('turns typed EGP into integer piastres without floats', () => {
    expect(parseMinorUnits('19.99')).toBe(1999) // 19.99 * 100 is 1998.9999999999998 as a float
    expect(parseMinorUnits('0.07')).toBe(7)
    expect(parseMinorUnits('1,250.5')).toBe(125050)
    expect(parseMinorUnits(' 500 ')).toBe(50000)
    expect(parseMinorUnits('١٢٥٠٫٥٠')).toBe(125050)
    expect(parseMinorUnits('1٬250')).toBe(125000)
    expect(parseMinorUnits('٣٬٥٠٠')).toBe(350000)
    expect(parseMinorUnits('1،250')).toBe(125000)
    expect(parseMinorUnits('0')).toBe(0)
    for (const bad of ['', '  ', '-5', '1.234', 'abc', '1e3', '.5', '5.', '1.2.3', '10000000.01', null, undefined]) expect(parseMinorUnits(bad), String(bad)).toBeNull()
    expect(parseMinorUnits('10000000')).toBe(1_000_000_000)
    expect(parseMinorUnits('50', 4000)).toBeNull()
  })

  it('shows piastres in an amount field', () => {
    expect(minorUnitsToInput(125050)).toBe('1250.50')
    expect(minorUnitsToInput(125000)).toBe('1250')
    expect(minorUnitsToInput(7)).toBe('0.07')
    expect(minorUnitsToInput(-1)).toBe('')
    expect(minorUnitsToInput(1.5)).toBe('')
    for (const v of [0, 1, 99, 100, 1999, 125050]) expect(parseMinorUnits(minorUnitsToInput(v))).toBe(v)
  })

  it('prices plans with integer arithmetic', () => {
    expect(planPrice(GROWTH, 'month')).toBe(149900)
    expect(planPrice(GROWTH, 'year')).toBe(1528980)
    expect(annualSaving(GROWTH)).toBe(149900 * 12 - 1528980)
    expect(Number.isInteger(annualSaving(STARTER))).toBe(true)
    expect(annualSaving({ monthly_price: 100, annual_price: 5000 })).toBe(0)
    expect(annualDiscount([STARTER, GROWTH, PRO])).toBe(15)
    expect(annualDiscount([])).toBe(0)
    expect(taxPercent(1400)).toBe('14')
    expect(taxPercent(1450)).toBe('14.5')
    expect(taxPercent(1405)).toBe('14.05')
    expect(couponLine({ kind: 'percent', value: 20 }, 'ar')).toEqual({ key: 'percent', value: '20' })
    expect(plain(couponLine({ kind: 'fixed', value: 10000 }, 'en').value)).toBe('EGP 100')
  })
})

describe('the subscription in plain words', () => {
  it('has Arabic and English copy for every status, sentence, reason and banner', () => {
    for (const s of SUBSCRIPTION_STATUSES) both(`billing.statusName.${s}`)
    for (const k of ['trialing', 'trialingChosen', 'active', 'activeYear', 'cancelling', 'pastDue', 'pastDueLimited', 'cancelled', 'expired']) both(`billing.status.${k}`)
    for (const r of [...ACCESS_REASONS, 'grace']) { both(`billing.banner.${r}`); both(`billing.banner.${r}Member`) }
    for (const a of ['choose', 'pay']) both(`billing.banner.action.${a}`)
    for (const s of INVOICE_STATUSES) both(`billing.invoice.status.${s}`)
    for (const k of INVOICE_KINDS) both(`billing.invoice.kind.${k}`)
    for (const l of INVOICE_LINE_TYPES) both(`billing.invoice.line.${l}`)
    for (const s of EXPORT_STATUSES) both(`billing.export.status.${s}`)
    for (const s of ['queued', 'running', 'failed', 'expired']) both(`billing.export.note.${s}`)
    for (const c of ['start', 'current', 'pending', 'keep', 'upgrade', 'downgrade', 'interval']) both(`billing.plans.action.${c}`)
    for (const c of ['start', 'keep', 'upgrade', 'downgrade', 'interval']) { both(`billing.plans.confirm.title.${c}`); both(`billing.plans.confirm.when.${c}`); both(`billing.plans.confirm.submit.${c}`); both(`billing.plans.done.${c}`) }
  })

  it('says what each status means', () => {
    const trial = { ends_at: '2026-12-20T00:00:00Z', included_orders: 100, days_left: 6 }
    expect(statusLine(sub({ status: 'trialing', plan_chosen: false, trial }))).toEqual({ key: 'trialing', date: trial.ends_at })
    expect(statusLine(sub({ status: 'trialing', trial })).key).toBe('trialingChosen')
    expect(statusLine(sub())).toEqual({ key: 'active', date: '2027-01-01T00:00:00Z' })
    expect(statusLine(sub({ interval: 'year' })).key).toBe('activeYear')
    expect(statusLine(sub({ cancel_at_period_end: true }))).toEqual({ key: 'cancelling', date: '2027-01-01T00:00:00Z' })
    // cancelled during the trial: it ends with the trial, not with a term that never started
    expect(statusLine(sub({ status: 'trialing', trial, cancel_at_period_end: true })).date).toBe(trial.ends_at)
    expect(cancelDate(sub({ status: 'trialing', trial }))).toBe(trial.ends_at)
    expect(statusLine(sub({ status: 'past_due', access: { state: 'full', reason: null, grace_ends_at: '2026-12-21T00:00:00Z' } }))).toEqual({ key: 'pastDue', date: '2026-12-21T00:00:00Z' })
    expect(statusLine(sub({ status: 'past_due', access: { state: 'limited', reason: 'payment_overdue', grace_ends_at: null } })).key).toBe('pastDueLimited')
    expect(statusLine(sub({ status: 'cancelled' })).key).toBe('cancelled')
    expect(statusLine(sub({ status: 'expired' })).key).toBe('expired')
  })

  it('shows the banner only when there is something to do, with the action for owners only', () => {
    expect(accessNotice(null, true)).toBeNull()
    expect(accessNotice(sub(), true)).toBeNull()
    expect(accessNotice(sub({ status: 'trialing' }), true)).toBeNull()

    const expired = sub({ status: 'expired', access: { state: 'limited', reason: 'trial_ended', grace_ends_at: null } })
    expect(accessNotice(expired, true)).toEqual({ key: 'trial_ended', date: null, action: { key: 'choose', to: '/settings/billing#plans' } })
    expect(accessNotice(expired, false)).toEqual({ key: 'trial_ended', date: null, action: null })

    const invoice = { id: 'inv-1', number: 'TRK-2026-000001', amount_due: 149900, due_at: '2026-12-21T00:00:00Z' }
    const overdue = sub({ status: 'past_due', open_invoice: invoice, access: { state: 'limited', reason: 'payment_overdue', grace_ends_at: null } })
    expect(accessNotice(overdue, true)?.action).toEqual({ key: 'pay', to: '/settings/billing?invoice=inv-1' })
    expect(accessNotice(sub({ status: 'cancelled', access: { state: 'limited', reason: 'cancelled', grace_ends_at: null } }), true)?.key).toBe('cancelled')

    // still in the grace days: full access, but say when it ends
    const grace = sub({ status: 'past_due', open_invoice: invoice, access: { state: 'full', reason: null, grace_ends_at: '2026-12-21T00:00:00Z' } })
    expect(accessNotice(grace, true)).toEqual({ key: 'grace', date: '2026-12-21T00:00:00Z', action: { key: 'pay', to: '/settings/billing?invoice=inv-1' } })
    expect(accessNotice(grace, false)?.action).toBeNull()

    // a reason this app does not know falls back on the status
    expect(accessNotice(sub({ status: 'past_due', access: { state: 'limited', reason: null, grace_ends_at: null } }), true)?.key).toBe('payment_overdue')
    expect(accessNotice(sub({ status: 'expired', access: { state: 'limited', reason: null, grace_ends_at: null } }), true)?.key).toBe('trial_ended')
  })
})

describe('choosing a plan', () => {
  it('knows an upgrade from a downgrade, an interval change, and the plan they already have', () => {
    expect(planChange(null, GROWTH, 'month')).toBe('start')
    expect(planChange(sub(), GROWTH, 'month')).toBe('current')
    expect(planChange(sub(), PRO, 'month')).toBe('upgrade')
    expect(planChange(sub(), STARTER, 'month')).toBe('downgrade')
    expect(planChange(sub(), GROWTH, 'year')).toBe('interval')
    expect(planChange(sub(), PRO, 'year')).toBe('interval')
    const pending = sub({ pending_change: { plan: 'starter', interval: 'month', at: '2027-01-01T00:00:00Z' } })
    expect(planChange(pending, STARTER, 'month')).toBe('pending')
    expect(planChange(pending, GROWTH, 'month')).toBe('keep')
    // the trial runs on Growth, but nothing is chosen until they choose
    expect(planChange(sub({ status: 'trialing', plan_chosen: false }), GROWTH, 'month')).toBe('start')
    expect(planChange(sub({ status: 'trialing', plan_chosen: true }), GROWTH, 'month')).toBe('current')
    expect(planChange(sub({ status: 'trialing', plan_chosen: true }), PRO, 'month')).toBe('start')
    expect(planChange(sub({ status: 'expired' }), GROWTH, 'month')).toBe('start')
    expect(planChange(sub({ status: 'cancelled' }), GROWTH, 'month')).toBe('start')
  })

  it('does not offer what the API would refuse', () => {
    expect(canChoose('current', 'active')).toBe(false)
    expect(canChoose('pending', 'active')).toBe(false)
    expect(canChoose('upgrade', 'active')).toBe(true)
    expect(canChoose('keep', 'active')).toBe(true)
    expect(canChoose('upgrade', 'past_due')).toBe(false)
    expect(canChoose('start', 'expired')).toBe(true)
  })

  it('builds the request body', () => {
    expect(subscriptionBody('pro', 'year', '')).toEqual({ plan: 'pro', interval: 'year' })
    expect(subscriptionBody('pro', 'month', '  partner20 ')).toEqual({ plan: 'pro', interval: 'month', coupon: 'PARTNER20' })
    expect(subscriptionBody('pro', 'month', '', true)).toEqual({ plan: 'pro', interval: 'month', start_now: true })
  })

  it('keeps one Idempotency-Key per attempt: reused on a retry, new when the choice changes', () => {
    let n = 0
    const keys = attemptKeys(() => `key-${++n}`)
    const first = keys.keyFor([subscriptionBody('pro', 'month', '')])
    // a double click, and a retry after the network dropped: the same attempt
    expect(keys.keyFor([subscriptionBody('pro', 'month', '')])).toBe(first)
    keys.failed({ status: 0, code: 'network' })
    expect(keys.keyFor([subscriptionBody('pro', 'month', '')])).toBe(first)
    keys.failed({ status: 503, code: 'gateway-unavailable' })
    expect(keys.keyFor([subscriptionBody('pro', 'month', '')])).toBe(first)
    keys.failed({ status: 409, code: 'idempotency-in-progress' })
    expect(keys.keyFor([subscriptionBody('pro', 'month', '')])).toBe(first)
    // a changed choice (another plan, a code, another interval) is a new attempt
    const second = keys.keyFor([subscriptionBody('pro', 'month', 'PARTNER20')])
    expect(second).not.toBe(first)
    expect(keys.keyFor([subscriptionBody('pro', 'year', 'PARTNER20')])).not.toBe(second)
    // a definite refusal ends the attempt: fixing the code and trying again is new
    const third = keys.keyFor([subscriptionBody('growth', 'month', 'OLD')])
    keys.failed({ status: 422, code: 'coupon-invalid' })
    expect(keys.keyFor([subscriptionBody('growth', 'month', 'OLD')])).not.toBe(third)
    // and so does success
    const fourth = keys.keyFor(['invoice-1'])
    keys.done()
    expect(keys.keyFor(['invoice-1'])).not.toBe(fourth)
  })
})

describe('usage', () => {
  it('fills the meter with whole percents', () => {
    expect(usageMeter({ used: 0, included: 300 })).toEqual({ percent: 0, over: false })
    expect(usageMeter({ used: 100, included: 300 })).toEqual({ percent: 33, over: false })
    expect(usageMeter({ used: 300, included: 300 })).toEqual({ percent: 100, over: false })
    expect(usageMeter({ used: 420, included: 300 })).toEqual({ percent: 100, over: true })
    expect(usageMeter({ used: 0, included: 0 })).toEqual({ percent: 0, over: false })
    expect(usageMeter({ used: 3, included: 0 })).toEqual({ percent: 100, over: true })
  })

  it('scales the chart to a round top and never hides a day with orders', () => {
    expect(chartTop(0)).toBe(5)
    expect(chartTop(7)).toBe(10)
    expect(chartTop(34)).toBe(50)
    expect(chartTop(100)).toBe(100)
    expect(chartTop(180)).toBe(200)
    const { top, bars } = usageBars([{ date: '2026-12-01', orders: 0 }, { date: '2026-12-02', orders: 1 }, { date: '2026-12-03', orders: 180 }])
    expect(top).toBe(200)
    expect(bars.map((b) => b.height)).toEqual([0, 2, 90])
    expect(usageBars([])).toEqual({ top: 5, bars: [] })
  })
})

describe('invoices, checkout and exports', () => {
  it('pays only an open invoice with something due', () => {
    expect(payable({ status: 'open', amount_due: 100 })).toBe(true)
    expect(payable({ status: 'open', amount_due: 0 })).toBe(false)
    expect(payable({ status: 'paid', amount_due: 0 })).toBe(false)
    expect(payable({ status: 'void', amount_due: 100 })).toBe(false)
  })

  it('sends the browser only to an http(s) checkout', () => {
    expect(safeCheckoutUrl('https://pay.example.test/c/1')).toBe('https://pay.example.test/c/1')
    expect(safeCheckoutUrl('http://localhost:3000/settings/billing/fake-checkout?payment=p1')).toContain('fake-checkout')
    for (const bad of ['javascript:alert(1)', 'data:text/html,x', '/settings/billing', '', null, undefined]) expect(safeCheckoutUrl(bad), String(bad)).toBeNull()
  })

  it('shows the fake checkout only for a payment the API said is fake', () => {
    const data = new Map<string, string>()
    const store = { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => void data.set(k, v), removeItem: (k: string) => void data.delete(k) }
    expect(isFakeCheckout(store, 'p1')).toBe(false)
    rememberCheckout(store, { payment_id: 'p1', gateway: 'fake' })
    expect(isFakeCheckout(store, 'p1')).toBe(true)
    expect(isFakeCheckout(store, 'p2')).toBe(false)
    expect(isFakeCheckout(store, '')).toBe(false)
    rememberCheckout(store, { payment_id: 'p3', gateway: 'paymob' })
    expect(isFakeCheckout(store, 'p3')).toBe(false)
    expect(isFakeCheckout(store, 'p1')).toBe(false)
    rememberCheckout(store, { payment_id: 'p1', gateway: 'fake' })
    forgetCheckout(store)
    expect(isFakeCheckout(store, 'p1')).toBe(false)
    expect(isFakeCheckout({ getItem: () => 'not json' }, 'p1')).toBe(false)
    expect(isFakeCheckout({ getItem: () => { throw new Error('blocked') } }, 'p1')).toBe(false)
  })

  it('reads an export past its expiry as expired, and knows when to look again', () => {
    const now = Date.parse('2026-12-14T12:00:00Z')
    expect(exportStatus({ status: 'ready', expires_at: '2026-12-15T12:00:00Z' }, now)).toBe('ready')
    expect(exportStatus({ status: 'ready', expires_at: '2026-12-14T11:59:00Z' }, now)).toBe('expired')
    expect(exportStatus({ status: 'ready', expires_at: null }, now)).toBe('ready')
    expect(exportStatus({ status: 'failed', expires_at: null }, now)).toBe('failed')
    expect(exportPending([{ status: 'ready' }, { status: 'running' }])).toBe(true)
    expect(exportPending([{ status: 'ready' }, { status: 'expired' }])).toBe(false)
    expect(fileSize(512, 'en')).toBe('512 B')
    expect(fileSize(655360, 'en')).toBe('640 KB')
    expect(fileSize(13002342, 'ar')).toBe('12.4 MB')
    expect(fileSize(null, 'en')).toBe('')
  })

  it('builds the organisation contact', () => {
    expect(mayOrganisationBilling('owner')).toBe(true)
    expect(mayOrganisationBilling('billing')).toBe(true)
    expect(mayOrganisationBilling('admin')).toBe(false)
    expect(mayOrganisationBilling(null)).toBe(false)
    expect(contactForm(null)).toEqual({ email: '', company_name: '', tax_id: '', address: '' })
    expect(contactBody({ email: ' pay@example.test ', company_name: ' Beit El Otn ', tax_id: '', address: '  ' })).toEqual({ email: 'pay@example.test', company_name: 'Beit El Otn', tax_id: null, address: null })
  })
})

describe('billing problems, in the seller\'s words', () => {
  it('has Arabic and English copy for every code and every reason a code is refused', () => {
    for (const code of [...BILLING_ERROR_CODES, 'email']) both(`billing.errors.${code}`)
    for (const reason of COUPON_REASONS) both(`billing.errors.coupon.${reason}`)
  })

  it('maps each refusal to its message', () => {
    expect(billingErrorKey({ status: 409, code: 'billing-past-due' })).toBe('billing.errors.billing-past-due')
    expect(billingErrorKey({ status: 409, code: 'subscription-not-running' })).toBe('billing.errors.subscription-not-running')
    expect(billingErrorKey({ status: 409, code: 'subscription-not-cancelling' })).toBe('billing.errors.subscription-not-cancelling')
    expect(billingErrorKey({ status: 409, code: 'invoice-not-open' })).toBe('billing.errors.invoice-not-open')
    expect(billingErrorKey({ status: 503, code: 'gateway-unavailable' })).toBe('billing.errors.gateway-unavailable')
    expect(billingErrorKey({ status: 429, code: 'export-limit' })).toBe('billing.errors.export-limit')
    expect(billingErrorKey({ status: 410, code: 'export-unavailable' })).toBe('billing.errors.export-unavailable')
    for (const reason of COUPON_REASONS) expect(billingErrorKey({ status: 422, code: 'coupon-invalid', reason })).toBe(`billing.errors.coupon.${reason}`)
    expect(billingErrorKey({ status: 422, code: 'coupon-invalid' })).toBe('billing.errors.coupon.unknown')
    expect(billingErrorKey({ status: 422, code: 'coupon-invalid', reason: 'something-new' })).toBe('billing.errors.coupon.unknown')
    expect(billingErrorKey({ status: 422, code: 'validation-failed', errors: { coupon: ['x'] } })).toBe('billing.errors.coupon.unknown')
    expect(billingErrorKey({ status: 422, code: 'validation-failed', errors: { email: ['x'] } })).toBe('billing.errors.email')
    // everything else: the app-wide copy
    expect(billingErrorKey({ status: 403, code: 'owner-only' })).toBe('errors.owner-only')
    expect(billingErrorKey({ status: 0, code: 'network' })).toBe('errors.network')
    expect(billingErrorKey({ status: 500, code: 'server-error' })).toBe('errors.server-error')
    expect(isCouponProblem({ status: 422, code: 'coupon-invalid', reason: 'expired' })).toBe(true)
    expect(isCouponProblem({ status: 409, code: 'billing-past-due' })).toBe(false)
  })

  it('keeps the reason of a problem', () => {
    expect(toProblem(422, { code: 'coupon-invalid', reason: 'used_up' }).reason).toBe('used_up')
    expect(toProblem(402, { code: 'billing-required', reason: 'trial_ended' }).reason).toBe('trial_ended')
    expect(toProblem(402, { code: 'billing-required', reason: 5 }).reason).toBeUndefined()
  })

  it('explains a refused campaign (402) with the way to the billing page', () => {
    expect(billingRequiredReason('trial_ended')).toBe('trial-ended')
    expect(billingRequiredReason('payment_overdue')).toBe('payment-overdue')
    expect(billingRequiredReason('cancelled')).toBe('cancelled')
    expect(billingRequiredReason(undefined)).toBe('other')
    for (const reason of ['trial_ended', 'payment_overdue', 'cancelled', 'new-reason']) {
      const err = campaignError(toProblem(402, { code: 'billing-required', reason }))
      expect(err.effect).toBe('billing')
      expect(err.key).toMatch(/^campaigns\.errors\.billing-required-/)
      both(err.key)
    }
    both('campaigns.errors.billing-action')
  })
})

describe('billing in the settings menu', () => {
  const all = () => true
  it('shows only with the permission and where billing is on', () => {
    const ids = (groups: ReturnType<typeof settingsNav>) => groups.flatMap((g) => g.items.map((i) => i.id))
    expect(ids(settingsNav(all, all))).toContain('billing')
    expect(ids(settingsNav(all, (f) => f !== 'billing'))).not.toContain('billing')
    expect(ids(settingsNav((p) => p !== 'billing.subscription.view', all))).not.toContain('billing')
    expect(settingsSection('/settings/billing')).toBe('billing')
    expect(settingsSection('/settings/billing/fake-checkout')).toBe('billing')
    expect(settingsSection('/settings/organisation/billing')).toBe('organisation')
    both('settingsNav.billing')
  })
})

describe('cancelling, overage and the plan change (S7, S33)', () => {
  it('offers to cancel only what can be cancelled', () => {
    expect(canCancel({ status: 'active', cancel_at_period_end: false, plan_chosen: true })).toBe(true)
    expect(canCancel({ status: 'active', cancel_at_period_end: true, plan_chosen: true })).toBe(false)
    expect(canCancel({ status: 'trialing', cancel_at_period_end: false, plan_chosen: false })).toBe(false)
  })
  it('sends a cap only with its mode, and only a whole number', () => {
    expect(overageBody('allow', 'x')).toEqual({ mode: 'allow' })
    expect(overageBody('cap', '١,٠٠٠')).toEqual({ mode: 'cap', cap: 1000 })
    expect([overageBody('cap', ''), overageBody('cap', '1.5'), overageBody('cap', '-1')]).toEqual([null, null, null])
  })
  it('lists only what differs between two plans', () => {
    const a = { included_orders: 300, seats: 1, numbers: 1, daily_broadcast_limit: 10 }
    expect(planDifferences(a as never, { ...a, seats: 5 } as never)).toEqual([{ key: 'seats', from: 1, to: 5 }])
  })
})
