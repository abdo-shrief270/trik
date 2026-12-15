/**
 * Pure logic of Settings › WhatsApp costs & budget (#136): amounts typed in USD and sent as millionths of a USD,
 * and what stops the form from being saved. Tested in tests/unit/reports.spec.ts.
 */
export const BUDGET_CATEGORIES = ['marketing', 'utility', 'authentication', 'service'] as const
export type BudgetCategory = (typeof BUDGET_CATEGORIES)[number]

/** The API's ceiling: 1,000,000 USD in millionths. */
export const BUDGET_MAX_MICROS = 1_000_000_000_000

export interface BudgetForm {
  /** USD as typed ("50", "12.5"); empty: no monthly budget. */
  monthly: string
  /** Separate caps per category are on. */
  perCategory: boolean
  categories: Record<BudgetCategory, string>
  hardStop: boolean
}

export const emptyBudgetForm = (): BudgetForm => ({
  monthly: '', perCategory: false, categories: { marketing: '', utility: '', authentication: '', service: '' }, hardStop: false,
})

/**
 * USD as typed → millionths of a USD. Empty → null (no limit). Accepts Arabic-Indic digits and an Arabic or English
 * decimal mark, at most two decimals. `undefined`: not an amount (letters, a minus, three decimals, above the ceiling).
 */
export function usdToMicros(text: string | null | undefined): number | null | undefined {
  const s = (text ?? '').trim()
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/[٫,]/g, '.')
  if (s === '') return null
  if (!/^\d{1,7}(\.\d{1,2})?$/.test(s)) return undefined
  const [whole = '0', cents = ''] = s.split('.')
  const micros = Number(whole) * 1_000_000 + Number(cents.padEnd(2, '0')) * 10_000
  return micros <= BUDGET_MAX_MICROS ? micros : undefined
}

/** Millionths of a USD → what the field shows ("50", "12.50"); null → "". */
export function microsToUsdInput(micros: number | null | undefined): string {
  if (micros == null) return ''
  const cents = Math.round(micros / 10_000)
  return cents % 100 === 0 ? String(cents / 100) : (cents / 100).toFixed(2)
}

export type BudgetProblem = 'amount' | 'over-monthly' | 'hard-stop-needs-limit'
export type BudgetField = 'monthly' | BudgetCategory | 'hardStop'

/**
 * What is wrong, per field. An amount must be a number; a category's cap can't be above the monthly budget (it
 * could never be reached); and stopping marketing at 100% needs something to measure against: a monthly budget or
 * a marketing cap.
 */
export function budgetProblems(form: BudgetForm): Partial<Record<BudgetField, BudgetProblem>> {
  const out: Partial<Record<BudgetField, BudgetProblem>> = {}
  const monthly = usdToMicros(form.monthly)
  if (monthly === undefined) out.monthly = 'amount'
  if (form.perCategory) {
    for (const c of BUDGET_CATEGORIES) {
      const cap = usdToMicros(form.categories[c])
      if (cap === undefined) out[c] = 'amount'
      else if (cap !== null && typeof monthly === 'number' && cap > monthly) out[c] = 'over-monthly'
    }
  }
  const marketing = form.perCategory ? usdToMicros(form.categories.marketing) : null
  if (form.hardStop && monthly == null && marketing == null && !out.monthly && !out.marketing) out.hardStop = 'hard-stop-needs-limit'
  return out
}

export interface BudgetPayload {
  monthly_micros: number | null
  categories: Record<BudgetCategory, number | null>
  hard_stop_marketing: boolean
}

/** The body of PUT /message-costs/budget (call it only when `budgetProblems` is empty). Caps turned off are cleared. */
export function budgetPayload(form: BudgetForm): BudgetPayload {
  const cap = (c: BudgetCategory) => (form.perCategory ? usdToMicros(form.categories[c]) ?? null : null)
  return {
    monthly_micros: usdToMicros(form.monthly) ?? null,
    categories: { marketing: cap('marketing'), utility: cap('utility'), authentication: cap('authentication'), service: cap('service') },
    hard_stop_marketing: form.hardStop,
  }
}

/** The form for a saved budget (null: none yet). */
export function budgetFormFrom(budget: { monthly_micros: number | null; categories?: Partial<Record<BudgetCategory, number | null>>; hard_stop_marketing: boolean } | null | undefined): BudgetForm {
  const form = emptyBudgetForm()
  if (!budget) return form
  form.monthly = microsToUsdInput(budget.monthly_micros)
  for (const c of BUDGET_CATEGORIES) form.categories[c] = microsToUsdInput(budget.categories?.[c])
  form.perCategory = BUDGET_CATEGORIES.some((c) => budget.categories?.[c] != null)
  form.hardStop = budget.hard_stop_marketing
  return form
}
