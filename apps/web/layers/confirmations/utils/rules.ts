/**
 * Pure logic of Settings › Confirmation (S14): the form with every section the API may leave out, and what an order
 * goes through with these rules (the "What happens to an order" card). Tested in tests/unit/confirmationRules.spec.ts.
 */
import type { components } from '~/types/api'
import { approvedLanguages, missingIn, pickLanguage, type NamedTemplate } from '../../settings/utils/templateLanguage'

export type ConfirmationSettings = components['schemas']['ConfirmationSettings']
export type ConfirmationForm = ConfirmationSettings & Required<Pick<ConfirmationSettings, 'ladder' | 'risk_actions' | 'checks' | 'upsell' | 'calls'>>

/** The settings as a form: the API's defaults where it left a section out. The deposit's terms are edited in Payments. */
export function rulesForm(s: ConfirmationSettings): ConfirmationForm {
  const form = JSON.parse(JSON.stringify(s)) as ConfirmationSettings
  delete form.deposits
  return {
    ...form,
    template_name: form.template_name ?? null,
    template_language: form.template_language ?? 'ar',
    number_id: form.number_id ?? null,
    reminder_template_name: form.reminder_template_name ?? null,
    address_template_name: form.address_template_name ?? null,
    reminder_after_minutes: form.reminder_after_minutes ?? 120,
    max_reminders: form.max_reminders ?? 1,
    escalate_after_minutes: form.escalate_after_minutes ?? 120,
    address_capture: form.address_capture ?? false,
    change_options: form.change_options ?? true,
    ladder: { quiet_hours: form.ladder?.quiet_hours ?? null, stop_on_reply: form.ladder?.stop_on_reply ?? true },
    risk_actions: { deposit_at: form.risk_actions?.deposit_at ?? null, call_at: form.risk_actions?.call_at ?? null, hold_at: form.risk_actions?.hold_at ?? null },
    checks: { enabled: false, duplicate_window_hours: 24, duplicate_action: 'flag', sms_fallback: false, stock: true, ...form.checks },
    upsell: { enabled: form.upsell?.enabled ?? false, offers: form.upsell?.offers ?? [] },
    calls: { retry_minutes: form.calls?.retry_minutes ?? 30, max_attempts: form.calls?.max_attempts ?? 3, team_id: form.calls?.team_id ?? null },
  }
}

/**
 * The confirmation, the reminder and the address request all go out in one language (`template_language`).
 * `templates` holds the number's approved ones.
 */
type Sent = Pick<ConfirmationSettings, 'template_name' | 'template_language' | 'reminder_template_name' | 'address_template_name' | 'max_reminders'>
/** The other two templates, when they are chosen, sent, and not approved in that language: the save waits for them. */
export function templateProblems(f: Sent, templates: readonly NamedTemplate[]): ('reminder_template_name' | 'address_template_name')[] {
  const wrong: ('reminder_template_name' | 'address_template_name')[] = []
  if (f.max_reminders && missingIn(templates, f.reminder_template_name, f.template_language)) wrong.push('reminder_template_name')
  if (missingIn(templates, f.address_template_name, f.template_language)) wrong.push('address_template_name')
  return wrong
}
/** Of those, the ones this edit made wrong (another template, or another language): one that was wrong before doesn't stop the rest from being saved. */
export const blockingTemplates = (f: Sent, saved: Sent, templates: readonly NamedTemplate[]) =>
  templateProblems(f, templates).filter((field) => f[field] !== saved[field] || f.template_language !== saved.template_language)
/** The confirmation template is approved in no language any more (paused, rejected or deleted on WhatsApp): nothing can be sent with it. */
export const templateGone = (f: Sent, templates: readonly NamedTemplate[]): boolean => !!f.template_name && !approvedLanguages(templates, f.template_name).length
/** The language to switch to when the confirmation template isn't approved in the saved one, else null. */
export function wrongLanguage(f: Sent, templates: readonly NamedTemplate[]): string | null {
  return missingIn(templates, f.template_name, f.template_language) ? pickLanguage(approvedLanguages(templates, f.template_name), f.template_language) : null
}

/** Two time fields → "22:00-09:00"; one of them empty means it isn't set yet. */
export const quietHours = (from: string, to: string): string | null => (from && to ? `${from}-${to}` : null)
export const quietParts = (v: string | null | undefined): [string, string] => { const [a, b] = (v ?? '').split('-'); return [a ?? '', b ?? ''] }

/** A score field: empty is off, else a whole number from 1 to 100. */
export function scoreValue(v: string | number | null | undefined): number | null {
  const text = String(v ?? '').trim()
  if (!text) return null
  return Math.max(1, Math.min(100, Math.round(Number(text)) || 1))
}

/** "10:00" and minutes choices: the usual ones, plus the saved value when it is another one (set through the API). */
export const withCurrent = (options: readonly number[], current: number | null | undefined): number[] =>
  current == null || options.includes(current) ? [...options] : [...options, current].sort((a, b) => a - b)

export type FlowTone = 'info' | 'warn' | 'bad' | 'muted'
export interface FlowStep { id: 'arrives' | 'message' | 'deposit' | 'call' | 'hold' | 'reminder' | 'escalate'; tone: FlowTone; from?: number; to?: number }

/**
 * The steps of the "What happens to an order" card: each risk action's band of scores (the strongest one wins: hold,
 * then call, then deposit), the message for the rest, the reminders and where the order ends.
 */
export function rulesFlow(f: ConfirmationForm, on: { risk: boolean; checks: boolean }): FlowStep[] {
  const bands: { id: 'deposit' | 'call' | 'hold'; at: number }[] = []
  if (on.risk) {
    // a stronger action at the same score or lower hides the weaker one above it
    let ceiling = 101
    for (const id of ['hold', 'call', 'deposit'] as const) {
      const at = f.risk_actions[`${id}_at`]
      if (at != null && at < ceiling) { bands.unshift({ id, at }); ceiling = at }
    }
  }
  const steps: FlowStep[] = on.checks && f.checks.enabled ? [{ id: 'arrives', tone: 'info' }] : []
  const lowest = bands[0]?.at
  if (lowest === undefined || lowest > 0) steps.push({ id: 'message', tone: 'info', ...(lowest === undefined ? {} : { to: lowest }) })
  bands.forEach((b, i) => {
    const next = bands[i + 1]?.at
    steps.push({ id: b.id, tone: b.id === 'deposit' ? 'warn' : 'bad', from: b.at, ...(next === undefined ? {} : { to: next - 1 }) })
  })
  if ((f.max_reminders ?? 0) > 0) steps.push({ id: 'reminder', tone: 'muted' })
  steps.push({ id: 'escalate', tone: 'muted' })
  return steps
}
