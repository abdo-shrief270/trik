import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { formatPiastres, PLANS, TRIAL, YEARLY_DISCOUNT } from '../../app/utils/plans'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

/**
 * The public price is the price that is billed: the constants of the pricing page against the launch rows of the API's
 * plan catalogue and the trial in its config, read as text (this job has no PHP and no database).
 */
const api = join(import.meta.dirname, '../../../api')
const migrations = join(api, 'modules/Billing/database/migrations')
const LAUNCH = '2026_12_21_000100_create_billing_plans.php'

const launch = readFileSync(join(migrations, LAUNCH), 'utf8')
const insert = launch.match(/insert into billing_plans \(([^)]*)\)\s*values([\s\S]*?)on conflict/)
const columns = (insert?.[1] ?? '').split(',').map((c) => c.trim())
const rows = [...(insert?.[2] ?? '').matchAll(/\(([^)]*)\)/g)].map((row) => {
  const values = row[1]!.split(',').map((v) => v.trim().replace(/^'|'$/g, ''))
  return Object.fromEntries(columns.map((c, i) => [c, values[i]]))
})

describe('the prices on the pricing page', () => {
  it('are the launch prices of the API, plan by plan', () => {
    expect(rows).toHaveLength(3)
    expect(PLANS.map((p) => ({ ...p }))).toEqual(
      rows.map((r) => ({
        key: r.key,
        monthlyPrice: Number(r.monthly_price),
        includedOrders: Number(r.included_orders),
        overagePrice: Number(r.overage_price),
        people: Number(r.seats),
        numbers: Number(r.numbers),
      })),
    )
    expect(rows.map((r) => Number(r.annual_discount_percent))).toEqual(PLANS.map(() => YEARLY_DISCOUNT))
  })

  it('are not changed by a later migration', () => {
    const others = readdirSync(migrations).filter((f) => f !== LAUNCH && /(update|insert into|table\(')\s*billing_plans\b/i.test(readFileSync(join(migrations, f), 'utf8')))
    expect(others, 'compare the pricing page with these migrations too').toEqual([])
  })

  it('the trial is the one the API gives', () => {
    const trial = readFileSync(join(api, 'config/billing.php'), 'utf8').match(/'trial' => \[([\s\S]*?)\n {4}\],/)?.[1] ?? ''
    expect(trial).toMatch(new RegExp(`'days' => ${TRIAL.days},`))
    expect(trial).toMatch(new RegExp(`'plan' => '${TRIAL.plan}',`))
    expect(trial).toMatch(new RegExp(`'included_orders' => ${TRIAL.includedOrders},`))
  })

  it('stand beside the right plan names in both languages', () => {
    expect(ar.pricing.plans.map((p) => p.name)).toEqual(rows.map((r) => r.name_ar))
    expect(en.pricing.plans.map((p) => p.name)).toEqual(rows.map((r) => r.name_en))
  })

  it('no price is typed into the copy: it comes from the constants', () => {
    // left out: who the plan is for ("Teams of 5 to 50")
    const text = (copy: typeof ar | typeof en) => JSON.stringify([copy.pricing, copy.meta.pricing], (key, value: unknown) => (key === 'for' ? undefined : value))
    for (const copy of [ar, en]) expect(text(copy)).not.toMatch(/\d/)
  })
})

describe('formatPiastres', () => {
  it.each([[49900, '499'], [149900, '1,499'], [150, '1.50'], [100, '1'], [75, '0.75']])('%i → %s', (piastres, text) => {
    expect(formatPiastres(piastres)).toBe(text)
  })
})
