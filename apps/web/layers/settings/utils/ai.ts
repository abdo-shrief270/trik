/**
 * Pure logic of Settings › AI agent (S20): the settings as a form, the hand-off reasons grouped as the results show
 * them, and money in millionths of a dollar. Tested in tests/unit/aiSettings.spec.ts.
 */
import type { components } from '~/types/api'

export type AiSettings = components['schemas']['AiSettings']
export type AiAction = NonNullable<AiSettings['allowed_actions']>[number]
/** What the agent may do, in the page's order; each changes nothing until the seller turns it on, except the first two. */
export const AI_ACTIONS = ['order_status', 'confirm_order', 'edit_order', 'cancel_order', 'create_order'] as const satisfies readonly AiAction[]
export const AI_TONES = ['friendly', 'formal', 'playful', 'concise'] as const
export const AI_DIALECTS = ['match', 'egyptian', 'gulf', 'levantine', 'msa'] as const

/** 20 USD, the API's default monthly budget. */
export const AI_DEFAULT_BUDGET = 20_000_000

export const aiForm = (s: AiSettings) => ({
  brand_name: s.brand_name ?? '', tone: s.tone ?? 'friendly', reply_language: s.reply_language ?? 'match', dialect: s.dialect ?? 'match', instructions: s.instructions ?? '',
  greeting_ar: s.greeting?.ar ?? '', greeting_en: s.greeting?.en ?? '', handoff_ar: s.handoff_message?.ar ?? '', handoff_en: s.handoff_message?.en ?? '',
  escalation_topics: [...(s.escalation_topics ?? [])], allowed_actions: [...(s.allowed_actions ?? [])].sort(), use_catalog: s.use_catalog ?? false, handoff_team_id: s.handoff_team_id ?? '',
  max_turns: String(s.max_turns ?? 8), budget: s.monthly_budget_micros == null ? '' : String(s.monthly_budget_micros / 1_000_000),
})
export type AiForm = ReturnType<typeof aiForm>

export type AiErrors = Partial<Record<'max_turns' | 'budget', true>>
export function validateAi(f: AiForm): AiErrors {
  const e: AiErrors = {}
  if (!/^\d+$/.test(String(f.max_turns).trim()) || Number(f.max_turns) < 1 || Number(f.max_turns) > 50) e.max_turns = true
  if (String(f.budget).trim() && (!/^\d+(\.\d{1,2})?$/.test(String(f.budget).trim()) || Number(f.budget) > 100_000)) e.budget = true
  return e
}
const text = (v: string) => v.trim() || null
/** Only what changed goes to the API (its own rule: only the fields sent change); a pair of texts goes together. */
export function aiBody(f: AiForm, changed: readonly (keyof AiForm)[]) {
  const all = {
    brand_name: text(f.brand_name), tone: f.tone, reply_language: f.reply_language, dialect: f.dialect, instructions: text(f.instructions), greeting: { ar: text(f.greeting_ar), en: text(f.greeting_en) },
    handoff_message: { ar: text(f.handoff_ar), en: text(f.handoff_en) }, escalation_topics: f.escalation_topics, allowed_actions: f.allowed_actions, use_catalog: f.use_catalog, handoff_team_id: f.handoff_team_id || null,
    max_turns: Number(f.max_turns), monthly_budget_micros: String(f.budget).trim() ? Math.round(Number(f.budget) * 1_000_000) : null,
  }
  const key: Partial<Record<keyof AiForm, keyof typeof all>> = { greeting_ar: 'greeting', greeting_en: 'greeting', handoff_ar: 'handoff_message', handoff_en: 'handoff_message', budget: 'monthly_budget_micros' }
  const send = new Set(changed.map((k) => key[k] ?? (k as keyof typeof all)))
  return Object.fromEntries(Object.entries(all).filter(([k]) => send.has(k as keyof typeof all))) as Partial<typeof all>
}
export const withAction = (list: readonly AiAction[], action: AiAction, on: boolean): AiAction[] => [...new Set(on ? [...list, action] : list.filter((a) => a !== action))].sort()

export const HANDOFF_GROUPS = ['person', 'topic', 'no_answer', 'limit', 'other'] as const
export type HandoffGroup = (typeof HANDOFF_GROUPS)[number]
const GROUP: Record<string, HandoffGroup> = {
  asked_for_person: 'person', person_typing: 'person', person_replied: 'person', escalation_topic: 'topic',
  no_answer: 'no_answer', no_approved_answer: 'no_answer', ungrounded: 'no_answer', ungrounded_numbers: 'no_answer', ungrounded_policy: 'no_answer', max_turns: 'limit', budget_reached: 'limit',
}
/** The API's reasons as five groups a seller knows, biggest first, empty ones left out. */
export function handoffGroups(reasons: readonly { reason?: string; count?: number }[] | undefined): { group: HandoffGroup; count: number }[] {
  const sum = new Map<HandoffGroup, number>()
  for (const r of reasons ?? []) { const g = GROUP[r.reason ?? ''] ?? 'other'; sum.set(g, (sum.get(g) ?? 0) + (r.count ?? 0)) }
  return [...sum].filter(([, n]) => n > 0).map(([group, count]) => ({ group, count })).sort((a, b) => b.count - a.count)
}

/** The window of the same length just before `from`: what the results are compared with. */
export function periodBefore(from: string, to: string): { from: string; to: string } {
  const day = 86_400_000
  const [a, b] = [Date.parse(`${from}T00:00:00Z`), Date.parse(`${to}T00:00:00Z`)]
  const length = b - a + day
  return { from: new Date(a - length).toISOString().slice(0, 10), to: new Date(a - day).toISOString().slice(0, 10) }
}
