import { describe, expect, it } from 'vitest'
import { helpTopicForPath } from '../../app/utils/help'
import { toProblem } from '../../app/utils/problem'
import { featureForPath, navLabel, reportsHome, settingsNav, shellNav } from '../../app/utils/shell'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { profitBefore, profitKnown,
  alertsSent, barWidth, durationUnit, exportFilename, formatLocalEstimate, formatUsd, funnelSteps, isDay, meterTone, microsToLocalMinor, presetRange, rangeDays,
  rangeFromQuery, rangeProblem, rangeQuery, resolveRange, scheduleProblems, shareOf, shiftDay, spentPercent, unsubscribeQuery, wholeDays,
} from '../../layers/analytics/utils/reports'
import { CAMPAIGN_ERROR_KEYS, FAILURE_CODES, campaignError, failureKey, sendBlockers } from '../../layers/campaigns/utils/campaigns'
import { freeReplyState } from '../../layers/inbox/utils/freeWindow'
import { budgetFormFrom, budgetPayload, budgetProblems, emptyBudgetForm, microsToUsdInput, usdToMicros } from '../../layers/settings/utils/messageBudget'

const at = (iso: string) => new Date(iso)
const key = (locale: unknown, path: string) => path.split('.').reduce<unknown>((o, k) => (o as Record<string, unknown> | undefined)?.[k], locale)

describe('report range: days of the workspace, not of the browser', () => {
  it('"today" is the day it is in the workspace time zone', () => {
    // 22:30 UTC on the 14th is already 00:30 on the 15th in Cairo (UTC+2 in winter)…
    expect(presetRange('today', 'Africa/Cairo', at('2026-12-14T22:30:00Z'))).toEqual({ from: '2026-12-15', to: '2026-12-15' })
    // …and still the 14th in UTC, and in New York
    expect(presetRange('today', 'UTC', at('2026-12-14T22:30:00Z'))).toEqual({ from: '2026-12-14', to: '2026-12-14' })
    expect(presetRange('today', 'America/New_York', at('2026-12-15T03:00:00Z'))).toEqual({ from: '2026-12-14', to: '2026-12-14' })
    // Riyadh (UTC+3) crosses midnight an hour before Cairo
    expect(presetRange('today', 'Asia/Riyadh', at('2026-12-14T21:30:00Z')).to).toBe('2026-12-15')
    expect(presetRange('today', 'Africa/Cairo', at('2026-12-14T21:30:00Z')).to).toBe('2026-12-14')
  })

  it('the presets count back from that day, both ends included', () => {
    const now = at('2026-12-14T22:30:00Z') // the 15th in Cairo
    expect(presetRange('7d', 'Africa/Cairo', now)).toEqual({ from: '2026-12-09', to: '2026-12-15' })
    expect(presetRange('30d', 'Africa/Cairo', now)).toEqual({ from: '2026-11-16', to: '2026-12-15' })
    expect(presetRange('90d', 'Africa/Cairo', now)).toEqual({ from: '2026-09-17', to: '2026-12-15' })
    expect(presetRange('month', 'Africa/Cairo', now)).toEqual({ from: '2026-12-01', to: '2026-12-15' })
    expect(rangeDays(presetRange('7d', 'Africa/Cairo', now))).toBe(7)
    expect(rangeDays(presetRange('30d', 'Africa/Cairo', now))).toBe(30)
  })

  it('the month starts on the workspace calendar: the 1st in Cairo while UTC is still on the 30th', () => {
    expect(presetRange('month', 'Africa/Cairo', at('2026-11-30T22:30:00Z'))).toEqual({ from: '2026-12-01', to: '2026-12-01' })
    expect(presetRange('month', 'UTC', at('2026-11-30T22:30:00Z'))).toEqual({ from: '2026-11-01', to: '2026-11-30' })
  })

  it('shifts days across months, years, leap days and a clock change without drifting', () => {
    expect(shiftDay('2026-03-01', -1)).toBe('2026-02-28')
    expect(shiftDay('2028-03-01', -1)).toBe('2028-02-29')
    expect(shiftDay('2026-12-31', 1)).toBe('2027-01-01')
    // Cairo moves its clocks on the last Friday of April: the day count must not lose or gain a day
    expect(presetRange('7d', 'Africa/Cairo', at('2026-04-27T10:00:00Z'))).toEqual({ from: '2026-04-21', to: '2026-04-27' })
  })

  it('accepts only real days', () => {
    expect(isDay('2026-12-15')).toBe(true)
    expect(isDay('2026-02-30')).toBe(false)
    expect(isDay('2026-13-01')).toBe(false)
    expect(isDay('15/12/2026')).toBe(false)
    expect(isDay(null)).toBe(false)
  })

  it('says why a custom range cannot be asked for', () => {
    const today = '2026-12-15'
    expect(rangeProblem('', '2026-12-10', today)).toBe('missing')
    expect(rangeProblem('2026-02-30', '2026-12-10', today)).toBe('invalid')
    expect(rangeProblem('2026-12-11', '2026-12-10', today)).toBe('order')
    expect(rangeProblem('2026-12-01', '2026-12-16', today)).toBe('future')
    expect(rangeProblem('2025-12-14', '2026-12-15', today)).toBe('too-long')
    expect(rangeProblem('2025-12-15', '2026-12-15', today)).toBeNull() // a year, as the API allows
    expect(rangeProblem('2026-12-15', '2026-12-15', today)).toBeNull()
  })

  it('"future" is judged by the workspace day: the 15th is allowed in Cairo before UTC gets there', () => {
    const now = at('2026-12-14T22:30:00Z')
    expect(resolveRange({ preset: 'custom', from: '2026-12-10', to: '2026-12-15' }, 'Africa/Cairo', now)).toEqual({ from: '2026-12-10', to: '2026-12-15' })
    expect(resolveRange({ preset: 'custom', from: '2026-12-10', to: '2026-12-15' }, 'UTC', now)).toBeNull()
    expect(resolveRange({ preset: '7d', from: 'junk', to: '' }, 'Africa/Cairo', now)).toEqual({ from: '2026-12-09', to: '2026-12-15' })
  })

  it('names the spreadsheet after the report and its days', () => {
    expect(exportFilename('costs', { from: '2026-12-01', to: '2026-12-15' }, '2026-12-15')).toBe('trik-costs-2026-12-01-2026-12-15.csv')
    expect(exportFilename('dashboard', null, '2026-12-15')).toBe('trik-dashboard-2026-12-15.csv')
  })
})

describe('the days a change is measured on, and the address', () => {
  it('leaves out today, which is not over, and has nothing to compare for today alone', () => {
    expect(wholeDays({ from: '2026-12-17', to: '2026-12-23' }, '2026-12-23')).toEqual({ from: '2026-12-17', to: '2026-12-22' })
    expect(wholeDays({ from: '2026-12-01', to: '2026-12-10' }, '2026-12-23')).toEqual({ from: '2026-12-01', to: '2026-12-10' })
    expect(wholeDays({ from: '2026-12-23', to: '2026-12-23' }, '2026-12-23')).toBeNull()
  })
  it('writes a period in the address and reads it back; anything else is no period', () => {
    for (const state of [{ preset: '7d' as const, from: '', to: '' }, { preset: 'custom' as const, from: '2026-12-01', to: '2026-12-15' }]) expect(rangeFromQuery(rangeQuery(state))).toEqual(state)
    for (const bad of [{}, { period: 'custom' }, { period: 'x' }, { period: ['7d'] }, { from: '2026-12-15', to: '2026-12-01' }, { from: '2026-02-30', to: '2026-03-01' }, { from: '2024-01-01', to: '2026-01-01' }]) expect(rangeFromQuery(bad)).toBeNull()
  })
})

describe('money in millionths of a USD', () => {
  it('shows dollars with Western digits in both languages, and small amounts with enough decimals', () => {
    expect(formatUsd(12_400_000, 'en')).toMatch(/^USD\s12\.40$/)
    expect(formatUsd(3600, 'en')).toMatch(/^USD\s0\.0036$/)
    expect(formatUsd(0, 'en')).toMatch(/^USD\s0\.00$/)
    expect(formatUsd(null, 'en')).toBe('–')
    expect(formatUsd(1_234_560_000, 'ar')).toMatch(/1,234\.56/)
    expect(formatUsd(12_400_000, 'ar')).not.toMatch(/[٠-٩]/)
  })

  it('shows the estimate in pounds and converts at the API rate', () => {
    expect(formatLocalEstimate({ amount_minor: 62_000, currency: 'EGP' }, 'en')).toMatch(/^EGP\s620$/)
    expect(formatLocalEstimate(null, 'en')).toBe('–')
    expect(microsToLocalMinor(50_000_000, 50)).toBe(250_000) // USD 50 at 50 → EGP 2,500
    expect(microsToLocalMinor(3600, 50)).toBe(18)
  })

  it('shares and bars never divide by zero', () => {
    expect(shareOf(3, 0)).toBeNull()
    expect(shareOf(3, 12)).toBe(0.25)
    expect(shareOf(20, 12)).toBe(1)
    expect(barWidth(0, 100)).toBe(0)
    expect(barWidth(1, 1000)).toBe(2)
    expect(barWidth(50, 100)).toBe(50)
    expect(barWidth(5, 0)).toBe(0)
  })

  it('reads a duration in one unit', () => {
    expect(durationUnit(45)).toEqual({ unit: 's', n: 45 })
    expect(durationUnit(540)).toEqual({ unit: 'min', n: 9 })
    expect(durationUnit(3 * 3600 + 1800)).toEqual({ unit: 'h', n: 3.5 })
    expect(durationUnit(3 * 86_400)).toEqual({ unit: 'd', n: 3 })
    expect(durationUnit(null)).toBeNull()
  })
})

describe('the order funnel', () => {
  it('gives each step its share of the orders placed and what did not make it', () => {
    const steps = funnelSteps({ placed: 200, contacted: 180, confirmed: 140, shipped: 130, delivered: 104, refused: 16, cancelled: 30 })
    expect(steps.map((s) => s.id)).toEqual(['placed', 'contacted', 'confirmed', 'shipped', 'delivered'])
    expect(steps.map((s) => s.lost)).toEqual([0, 20, 40, 10, 26])
    expect(steps[4]?.ofPlaced).toBe(0.52)
    expect(funnelSteps({ placed: 0, contacted: 0, confirmed: 0, shipped: 0, delivered: 0, refused: 0, cancelled: 0 })[1]?.ofPlaced).toBeNull()
  })
})

describe('the budget meter', () => {
  it('is calm until 80%, amber from there, red at 100%', () => {
    expect(meterTone(null)).toBe('default')
    expect(meterTone(79)).toBe('default')
    expect(meterTone(80)).toBe('warning')
    expect(meterTone(99)).toBe('warning')
    expect(meterTone(100)).toBe('danger')
    expect(meterTone(140)).toBe('danger')
  })

  it('never shows more than a full bar, and no bar without a budget', () => {
    expect(spentPercent(31_000_000, 50_000_000)).toBe(62)
    expect(spentPercent(80_000_000, 50_000_000)).toBe(100)
    expect(spentPercent(10, null)).toBeNull()
    expect(spentPercent(10, 0)).toBe(100)
    expect(spentPercent(0, 0)).toBe(0)
  })

  it('lists the alert levels already sent for a scope', () => {
    const budget = { alerts: [{ scope: 'total', level: 80 as const, at: '' }, { scope: 'total', level: 50 as const, at: '' }, { scope: 'marketing', level: 100 as const, at: '' }] }
    expect(alertsSent(budget)).toEqual([50, 80])
    expect(alertsSent(budget, 'marketing')).toEqual([100])
    expect(alertsSent(null)).toEqual([])
  })
})

describe('the budget form', () => {
  it('reads dollars as typed, in either digits, into millionths', () => {
    expect(usdToMicros('50')).toBe(50_000_000)
    expect(usdToMicros(' 12.5 ')).toBe(12_500_000)
    expect(usdToMicros('12.50')).toBe(12_500_000)
    expect(usdToMicros('٥٠')).toBe(50_000_000)
    expect(usdToMicros('١٢٫٥')).toBe(12_500_000)
    expect(usdToMicros('0')).toBe(0)
    expect(usdToMicros('')).toBeNull()
    expect(usdToMicros(null)).toBeNull()
  })

  it('refuses what is not an amount', () => {
    for (const bad of ['abc', '-5', '12.345', '1e3', '1,000.5', '12 USD', '99999999']) expect(usdToMicros(bad), bad).toBeUndefined()
    expect(usdToMicros('1000000')).toBe(1_000_000_000_000) // the API's ceiling
    expect(usdToMicros('1000000.01')).toBeUndefined()
  })

  it('shows a saved amount the way it is typed', () => {
    expect(microsToUsdInput(50_000_000)).toBe('50')
    expect(microsToUsdInput(12_500_000)).toBe('12.50')
    expect(microsToUsdInput(null)).toBe('')
    expect(usdToMicros(microsToUsdInput(12_340_000))).toBe(12_340_000)
  })

  it('finds what stops saving', () => {
    const form = emptyBudgetForm()
    expect(budgetProblems(form)).toEqual({})
    form.monthly = 'lots'
    expect(budgetProblems(form)).toEqual({ monthly: 'amount' })
    form.monthly = '50'
    form.perCategory = true
    form.categories.marketing = '60'
    form.categories.utility = 'x'
    expect(budgetProblems(form)).toEqual({ marketing: 'over-monthly', utility: 'amount' })
    form.categories.marketing = '50'
    form.categories.utility = ''
    expect(budgetProblems(form)).toEqual({})
  })

  it('the hard stop needs something to stop at: a monthly budget or a marketing limit', () => {
    const form = emptyBudgetForm()
    form.hardStop = true
    expect(budgetProblems(form)).toEqual({ hardStop: 'hard-stop-needs-limit' })
    form.monthly = '50'
    expect(budgetProblems(form)).toEqual({})
    form.monthly = ''
    form.perCategory = true
    form.categories.marketing = '20'
    expect(budgetProblems(form)).toEqual({})
    // a marketing limit typed but switched off does not count
    form.perCategory = false
    expect(budgetProblems(form)).toEqual({ hardStop: 'hard-stop-needs-limit' })
    // a typo is reported as a typo, not as a missing limit
    form.monthly = 'x'
    expect(budgetProblems(form)).toEqual({ monthly: 'amount' })
  })

  it('builds the request: limits switched off are cleared, not left behind', () => {
    const form = budgetFormFrom({ monthly_micros: 50_000_000, categories: { marketing: 20_000_000, utility: null }, hard_stop_marketing: true })
    expect(form).toMatchObject({ monthly: '50', perCategory: true, hardStop: true, categories: { marketing: '20', utility: '' } })
    expect(budgetPayload(form)).toEqual({ monthly_micros: 50_000_000, categories: { marketing: 20_000_000, utility: null, authentication: null, service: null }, hard_stop_marketing: true })
    form.perCategory = false
    form.monthly = ''
    expect(budgetPayload(form)).toEqual({ monthly_micros: null, categories: { marketing: null, utility: null, authentication: null, service: null }, hard_stop_marketing: true })
    expect(budgetFormFrom(null)).toEqual(emptyBudgetForm())
  })
})

describe('the free reply marker', () => {
  const now = Date.parse('2026-12-15T10:00:00Z')
  const inMs = (h: number, m = 0) => new Date(now + h * 3_600_000 + m * 60_000).toISOString()

  it('counts down to the end of the 24-hour window for a free-tier reply', () => {
    expect(freeReplyState({ open: true, closes_at: inMs(5, 20), free_until: null, free_reply: true, free_reason: 'free_tier' }, now)).toEqual({ kind: 'free', reason: 'free_tier', hours: 5, minutes: 20 })
    // 30 seconds later the minute has not turned for the user yet; a minute later it has
    expect(freeReplyState({ open: true, closes_at: inMs(5, 20), free_reply: true, free_reason: 'free_tier' }, now + 61_000)).toMatchObject({ hours: 5, minutes: 18 })
  })

  it('an entry point is free until the window closes or its free days end, whichever comes first', () => {
    expect(freeReplyState({ open: true, closes_at: inMs(20), free_until: inMs(50), free_reply: true, free_reason: 'entry_point' }, now)).toEqual({ kind: 'free', reason: 'entry_point', hours: 20, minutes: 0 })
    expect(freeReplyState({ open: true, closes_at: inMs(20), free_until: inMs(2, 5), free_reply: true, free_reason: 'entry_point' }, now)).toEqual({ kind: 'free', reason: 'entry_point', hours: 2, minutes: 5 })
    // Meta keeps it open for up to 7 days: on the sixth the customer writes again, and the answer is still free
    expect(freeReplyState({ open: true, closes_at: inMs(24), free_until: inMs(30), free_reply: true, free_reason: 'entry_point' }, now)).toEqual({ kind: 'free', reason: 'entry_point', hours: 24, minutes: 0 })
    expect(freeReplyState({ open: true, closes_at: inMs(24 * 5 + 20), free_until: inMs(24 * 5 + 2), free_reply: true, free_reason: 'entry_point' }, now + 24 * 5 * 3_600_000)).toEqual({ kind: 'free', reason: 'entry_point', hours: 2, minutes: 0 })
  })

  it('stops being free the moment the entry point runs out, without waiting for the API', () => {
    const window = { open: true, closes_at: inMs(20), free_until: inMs(1), free_reply: true, free_reason: 'entry_point' as const }
    expect(freeReplyState(window, now)?.kind).toBe('free')
    expect(freeReplyState(window, now + 3_600_000 + 1)).toBeNull() // free_reply said "entry point": no longer true, and nothing else is known
  })

  it('needs a template once the window has closed, even if the list still says open', () => {
    expect(freeReplyState({ open: false, closes_at: null, free_reply: false }, now)).toEqual({ kind: 'template' })
    expect(freeReplyState({ open: true, closes_at: inMs(0, -1), free_reply: true, free_reason: 'free_tier' }, now)).toEqual({ kind: 'template' })
  })

  it('a reply is paid when the window is open and the free messages are used up', () => {
    expect(freeReplyState({ open: true, closes_at: inMs(3), free_until: null, free_reply: false, free_reason: null }, now)).toEqual({ kind: 'paid' })
  })

  it('says nothing without window data, and does not depend on the browser time zone', () => {
    expect(freeReplyState(null, now)).toBeNull()
    expect(freeReplyState({ open: true, closes_at: inMs(3) }, now)).toBeNull() // an older API: no free_reply
    // the same instant written with a Cairo offset gives the same countdown
    expect(freeReplyState({ open: true, closes_at: '2026-12-15T17:20:00+02:00', free_reply: true, free_reason: 'free_tier' }, now)).toMatchObject({ hours: 5, minutes: 20 })
  })
})

describe('403 message-budget-reached (#136)', () => {
  const problem = toProblem(403, { code: 'message-budget-reached', scope: 'marketing', limit_micros: 20_000_000, spent_micros: 18_000_000, estimate_micros: 5_000_000 })

  it('is explained in our own words, and asks for the preview again with the way to the budget', () => {
    expect(campaignError(problem)).toEqual({ key: 'campaigns.errors.message-budget-reached', params: undefined, effect: 'budget' })
    expect(problem.extra).toMatchObject({ scope: 'marketing', limit_micros: 20_000_000 })
  })

  it('a plain 403 still reads as "no permission"', () => {
    expect(campaignError(toProblem(403, { code: 'forbidden' })).key).toBe('errors.forbidden')
    expect(campaignError(toProblem(403, { code: 'missing-permission' })).key).toBe('campaigns.errors.missing-permission')
  })

  it('stops the send button before the request, when the preview already says so', () => {
    expect(sendBlockers({ audience_count: 120, problems: ['message-budget-reached'] }, 'now')).toEqual(['message-budget-reached'])
    expect(sendBlockers({ audience_count: 120, problems: [] }, 'now')).toEqual([])
  })

  it('a campaign the budget stopped later says why', () => {
    expect(FAILURE_CODES).toContain('message-budget-reached')
    expect(failureKey('message-budget-reached')).toBe('campaigns.failure.message-budget-reached')
  })

  it('has its copy in both languages', () => {
    expect(CAMPAIGN_ERROR_KEYS).toContain('message-budget-reached')
    for (const locale of [ar, en]) {
      expect(key(locale, 'campaigns.errors.message-budget-reached')).toBeTypeOf('string')
      expect(key(locale, 'campaigns.failure.message-budget-reached')).toBeTypeOf('string')
      expect(key(locale, 'campaigns.cost.blockedTitle')).toBeTypeOf('string')
    }
  })
})

describe('reports in the shell', () => {
  const all = () => true
  const without = (...missing: string[]) => (p: string) => !missing.includes(p)
  const on = (f: string) => f !== 'none'
  const off = (f: string) => f !== 'reports'

  it('Results becomes Reports where the reports area is on', () => {
    const item = shellNav(all, on).rail.find((i) => i.id === 'results')
    expect(item).toMatchObject({ to: '/reports', label: 'reports' })
    expect(navLabel(item!)).toBe('reports')
    const before = shellNav(all, off).rail.find((i) => i.id === 'results')
    expect(before).toMatchObject({ to: '/results' })
    expect(navLabel(before!)).toBe('results')
  })

  it('an agent who only sees their own numbers goes straight to them; without either permission there is nothing', () => {
    expect(reportsHome(all)).toBe('/reports')
    expect(reportsHome(without('analytics.reports.view'))).toBe('/reports/agents')
    expect(reportsHome(without('analytics.reports.view', 'analytics.performance.view'))).toBeNull()
    expect(shellNav(without('analytics.reports.view'), on).rail.find((i) => i.id === 'results')?.to).toBe('/reports/agents')
    expect(shellNav(without('analytics.reports.view', 'analytics.performance.view'), on).rail.map((i) => i.id)).not.toContain('results')
    // where reports are off, that agent has no Results either (the pilot page needs analytics.reports.view)
    expect(shellNav(without('analytics.reports.view'), off).rail.map((i) => i.id)).not.toContain('results')
  })

  it('the report pages belong to the reports feature; the confirmation report still comes with orders', () => {
    expect(featureForPath('/reports')).toBe('reports')
    expect(featureForPath('/reports/costs')).toBe('reports')
    expect(featureForPath('/reports/campaigns/abc')).toBe('reports')
    expect(featureForPath('/reports/confirmation')).toBe('orders')
    expect(featureForPath('/results')).toBeNull()
    expect(featureForPath('/unsubscribe')).toBeNull()
  })

  it('the settings sections show only with the feature and the permission', () => {
    const ids = (groups: ReturnType<typeof settingsNav>) => groups.flatMap((g) => g.items.map((i) => i.id))
    expect(ids(settingsNav(all, all))).toEqual(expect.arrayContaining(['messageCosts', 'reportEmails']))
    expect(ids(settingsNav(all, off))).not.toContain('reportEmails')
    // Costs has two pages: WhatsApp messages (reports) and Products and profit (profit)
    expect(ids(settingsNav(all, (f) => f !== 'reports' && f !== 'profit'))).not.toContain('messageCosts')
    expect(ids(settingsNav(all, (f) => f === 'profit'))).toContain('messageCosts')
    expect(ids(settingsNav(without('analytics.reports.view'), all))).not.toContain('reportEmails')
    for (const locale of [ar, en]) for (const k of ['settingsNav.messageCosts', 'settingsNav.reportEmails', 'nav.reports', 'nav.short.reports']) expect(key(locale, k), k).toBeTypeOf('string')
  })

  it('each page opens its own guide', () => {
    expect(helpTopicForPath('/reports')).toBe('reports')
    expect(helpTopicForPath('/reports/funnel')).toBe('reports-funnel')
    expect(helpTopicForPath('/reports/costs')).toBe('costs-and-budget')
    expect(helpTopicForPath('/reports/confirmation')).toBe('results')
    expect(helpTopicForPath('/results')).toBe('results')
    expect(helpTopicForPath('/settings/message-costs')).toBe('costs-and-budget')
    expect(helpTopicForPath('/settings/report-emails')).toBe('reports-email')
  })
})

describe('scheduled reports and the unsubscribe link', () => {
  it('a schedule needs a recipient', () => {
    expect(scheduleProblems({ recipients: [] })).toEqual(['recipients'])
    expect(scheduleProblems({ recipients: ['a'] })).toEqual([])
  })

  it('takes the three signed parts of the link and nothing else', () => {
    const u = '0b6f1c1e-6a43-4c55-9f1e-000000000001'
    const w = '0b6f1c1e-6a43-4c55-9f1e-000000000002'
    const signature = 'a'.repeat(64)
    expect(unsubscribeQuery({ u, w, signature, utm: 'x' })).toEqual({ u, w, signature })
    expect(unsubscribeQuery({ u, w })).toBeNull()
    expect(unsubscribeQuery({ u: 'me', w, signature })).toBeNull()
    expect(unsubscribeQuery({ u, w, signature: 'not hex!' })).toBeNull()
    expect(unsubscribeQuery({ u: [u, u], w, signature })).toBeNull()
  })
})

describe('is it a profit?', () => {
  it('is not while no product has a cost: the sales would read as profit', () => {
    expect(profitKnown({ revenue: 960_00, product_cost: 0, estimated_orders: 3 })).toBe(false)
    expect(profitKnown({ revenue: 960_00, product_cost: 100, estimated_orders: 2 })).toBe(true)
    expect(profitKnown({ revenue: 960_00, product_cost: 0, estimated_orders: 0 })).toBe(true) // a cost of 0 was entered
    expect(profitKnown({ revenue: 0, product_cost: 0, estimated_orders: 0 })).toBe(true) // nothing sold: ads and messages only
  })

  it('is not compared with a period before that had no product cost', () => {
    expect(profitBefore({ revenue: 960_00, product_cost: 0, estimated_orders: 3, profit: 900_00 })).toBeNull()
    expect(profitBefore({ revenue: 960_00, product_cost: 400_00, estimated_orders: 0, profit: 500_00 })).toBe(500_00)
    expect(profitBefore(null)).toBeNull()
  })
})
