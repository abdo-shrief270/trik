export const ASSIST_TONES = ['friendly', 'formal', 'concise', 'apologetic', 'playful', 'shorter'] as const
export type AssistTone = (typeof ASSIST_TONES)[number]

export interface Suggestion { text: string; sources: string[] }

/**
 * The suggested reply (W19, feature `ai_assist`, permission `ai.assist.use`): a draft for the open conversation that
 * is never sent by itself. It can be asked again, rewritten in a tone, translated, spell-checked, and the chat can be
 * summarised. `problem` holds the one reason the last request gave nothing (the model is off, busy, or refused).
 */
export function useReplyAssist(conversation: () => string | null | undefined) {
  const suggestion = ref<Suggestion | null>(null)
  const summary = ref<string | null>(null)
  const busy = ref<'suggest' | 'rewrite' | 'translate' | 'spelling' | 'summary' | null>(null)
  const problem = ref<string | null>(null)
  const open = ref(false)
  let run = 0

  const params = (id: string) => ({ ...inWorkspace(), path: { conversation: id } })
  /** The i18n key (under `inbox.assist.errors`) for a failed request. */
  function reason(e: unknown): string {
    if (e instanceof ApiError && e.code === 'ai-unavailable') {
      const why = typeof e.problem.reason === 'string' ? e.problem.reason : ''
      return ['not-configured', 'provider-error', 'rate-limited', 'refused', 'unsupported'].includes(why) ? why : 'provider-error'
    }
    if (e instanceof ApiError && e.code === 'ai-budget-reached') return 'budget'
    if (e instanceof ApiError && e.code === 'ai-channel-unsupported') return 'unsupported'
    if (e instanceof ApiError && (e.status === 403 || e.status === 404)) return 'off'
    if (e instanceof ApiError && e.status === 429) return 'rate-limited'
    return 'failed'
  }
  async function attempt<T>(kind: NonNullable<typeof busy.value>, fn: () => Promise<T>): Promise<T | null> {
    const id = conversation()
    if (!id || busy.value) return null
    const mine = ++run
    busy.value = kind
    problem.value = null
    try {
      const result = await fn()
      return mine === run && conversation() === id ? result : null
    } catch (e) {
      if (mine === run) problem.value = reason(e)
      return null
    } finally {
      if (mine === run) busy.value = null
    }
  }

  async function suggest() {
    const id = conversation()
    if (!id) return
    open.value = true
    const res = await attempt('suggest', () => call(useApi().POST('/ai/assist/conversations/{conversation}/suggestion', { params: params(id) })))
    const text = res?.data?.text?.trim()
    if (text) suggestion.value = { text, sources: (res?.data?.sources ?? []).map((s) => s.title ?? '').filter(Boolean) }
    else if (res && !problem.value) problem.value = 'empty'
  }
  async function compose(operation: 'rewrite' | 'spelling' | 'translate', extra: { tone?: AssistTone; target_language?: 'ar' | 'en' } = {}) {
    const text = suggestion.value?.text
    if (!text) return
    const res = await attempt(operation, () => call(useApi().POST('/ai/assist/compose', { params: inWorkspace(), body: { operation, text, ...extra } })))
    const next = res?.data?.text?.trim()
    if (next && suggestion.value) suggestion.value = { ...suggestion.value, text: next }
  }
  async function summarise() {
    const id = conversation()
    if (!id) return
    open.value = true
    const res = await attempt('summary', () => call(useApi().POST('/ai/assist/conversations/{conversation}/summary', { params: params(id) })))
    const text = res?.data?.text?.trim()
    if (text) summary.value = text
  }
  function close() {
    run++
    open.value = false
    suggestion.value = null
    summary.value = null
    problem.value = null
    busy.value = null
  }
  watch(conversation, close)
  return { suggestion, summary, busy, problem, open, suggest, compose, summarise, close }
}
