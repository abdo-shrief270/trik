/**
 * The plans as the pricing page shows them: the launch prices of the API's catalogue (`billing_plans`), in EGP. Money is
 * in piastres, as in the API (49900 = EGP 499). Constants, not a request at build time: the site is built in CI and in
 * the release's image, where the live API must not decide whether, or with which prices, a page comes out.
 * tests/unit/plans.spec.ts compares them with the API's migration and trial. A price changed in Trik HQ (Plans) is not
 * seen by that test: change it here too, in the same release.
 */
export interface PlanTerms {
  key: string
  monthlyPrice: number
  includedOrders: number
  /** Each order over the bundle. */
  overagePrice: number
  people: number
  numbers: number
}

/** In the order of `pricing.plans` in the locale files. */
export const PLANS: readonly PlanTerms[] = [
  { key: 'starter', monthlyPrice: 49900, includedOrders: 300, overagePrice: 150, people: 1, numbers: 1 },
  { key: 'growth', monthlyPrice: 149900, includedOrders: 1500, overagePrice: 100, people: 5, numbers: 2 },
  { key: 'pro', monthlyPrice: 399900, includedOrders: 5000, overagePrice: 75, people: 50, numbers: 5 },
]

/** Percent off twelve months when a year is paid at once; the same for every plan. */
export const YEARLY_DISCOUNT = 15

/** What every new workspace starts with. */
export const TRIAL = { days: 14, plan: 'growth', includedOrders: 100 } as const

/** What a month with this many orders comes to on a plan, in piastres: its price and the orders over its bundle. */
export function monthlyCost(plan: PlanTerms, ordersPerMonth: number): number {
  return plan.monthlyPrice + Math.max(0, ordersPerMonth - plan.includedOrders) * plan.overagePrice
}

/** Index of the cheapest plan for the monthly orders; when two cost the same, the bigger one. */
export function planFor(ordersPerMonth: number): number {
  const costs = PLANS.map((plan) => monthlyCost(plan, ordersPerMonth))
  return costs.lastIndexOf(Math.min(...costs))
}

/** Piastres as pounds in Western digits, as the seller app writes them: "1,499", "1.50", never "1,499.00". */
export function formatPiastres(piastres: number): string {
  const digits = piastres % 100 === 0 ? 0 : 2
  return (piastres / 100).toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits })
}
