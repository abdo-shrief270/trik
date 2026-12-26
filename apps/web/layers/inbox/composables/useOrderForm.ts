import { useAttempt } from '../../orders/composables/useOrderOps'
import {
  blocker, draftKeyOf, dropDraft, emptyDraft, estimate, fillFrom, placeBody, quoteBody, readDraft, sameMoney, saveDraft, withQuote,
  type OrderDraft, type OrderFormStart, type OrderQuote, type PlacedOrder,
} from '../utils/orderForm'

const QUOTE_PAUSE_MS = 350

/**
 * The order form of one conversation (#112): what the customer and the shop start it with, the draft kept in this tab, the
 * API's price for it, and sending it. The numbers on the screen are ours for a moment and the API's after it; an order goes
 * out only on the API's, with what the agent saw (`version`), so a price that moved is shown before anything is sent.
 */
export function useOrderForm(conversationId: string) {
  const session = useSessionStore()
  const key = draftKeyOf(session.user?.id ?? '', session.workspaceId ?? '', conversationId)
  const store = () => { try { return import.meta.client ? sessionStorage : null } catch { return null } }

  const kept = readDraft(store(), key)
  const draft = ref<OrderDraft>(kept ?? emptyDraft())
  /** An unfinished form was here: it is said once, with "start again". */
  const restored = ref(!!kept)
  const start = ref<OrderFormStart | null>(null)
  const loading = ref(true)
  const loadError = ref<ApiError | null>(null)
  const placed = ref<PlacedOrder | null>(null)
  const currency = computed(() => start.value?.currency ?? 'EGP')
  const path = { conversation: conversationId }

  async function load() {
    loading.value = true
    loadError.value = null
    try {
      const res = await call(useApi().GET('/inbox/conversations/{conversation}/order-form', { params: { ...inWorkspace(), path } }))
      start.value = res.data
      draft.value = fillFrom(draft.value, res.data)
    } catch (e) {
      loadError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      loading.value = false
    }
  }

  // ---------- the price ----------
  const quote = ref<OrderQuote | null>(null)
  /** What the last quote answers: the form as it was when it was asked. */
  const quotedFor = ref('')
  const quoteFailed = ref(false)
  const pricing = ref(false)
  const body = computed(() => (start.value ? JSON.stringify(quoteBody(draft.value, currency.value)) : ''))
  const fresh = computed(() => !!quote.value && quotedFor.value === body.value)
  let turn = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  function take(answer: OrderQuote, asked: string) {
    const same = body.value === asked
    quote.value = answer
    if (same) draft.value.lines = withQuote(draft.value.lines, answer) // nobody touched the form meanwhile
    quotedFor.value = same ? body.value : asked
    quoteFailed.value = false
  }
  async function price(): Promise<OrderQuote> {
    clearTimeout(timer)
    const mine = ++turn
    const asked = body.value
    pricing.value = true
    try {
      const res = await call(useApi().POST('/inbox/conversations/{conversation}/order-form/quote', { params: { ...inWorkspace(), path }, body: JSON.parse(asked) }))
      if (mine === turn) take(res.data, asked)
      return res.data
    } catch (e) {
      if (mine === turn) quoteFailed.value = true
      throw e
    } finally {
      if (mine === turn) pricing.value = false
    }
  }
  watch(body, (now) => {
    clearTimeout(timer)
    if (!now || now === quotedFor.value || placed.value) return
    timer = setTimeout(() => void price().catch(() => {}), quote.value ? QUOTE_PAUSE_MS : 0)
  })
  // back online: the price that couldn't be asked for is asked again
  const online = useOnline()
  watch(online, (on) => { if (on && quoteFailed.value) void price().catch(() => {}) })

  const sums = computed(() => estimate(draft.value, quote.value, currency.value))
  const blocked = computed(() => blocker(draft.value, quote.value, fresh.value, currency.value))
  const short = computed(() => !!quote.value?.short && fresh.value)

  // ---------- sending ----------
  const send = useAttempt(async (idempotencyKey: string, order: ReturnType<typeof placeBody>) => {
    const res = await call(useApi().POST('/inbox/conversations/{conversation}/order-form', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': idempotencyKey }, path }, body: order,
    }))
    return res.data
  })
  const checking = ref(false)
  /**
   * `placed`: saved. `changed`: the numbers aren't what the agent was looking at: they are on the screen now, nothing was sent.
   * Throws what the API said otherwise; the draft stays, and sending it again never makes a second order.
   */
  async function submit(): Promise<'placed' | 'changed' | 'busy'> {
    if (checking.value || send.busy.value) return 'busy'
    checking.value = true
    try {
      const seen = { ...sums.value, short: quote.value?.short ?? false }
      let priced = quote.value
      if (!fresh.value || !priced) {
        priced = await price()
        if (!sameMoney(seen, priced) || blocked.value) return 'changed'
      }
      const answer = await send.run(placeBody(draft.value, priced, currency.value))
      if (!answer) return 'busy'
      placed.value = answer
      dropDraft(store(), key)
      return 'placed'
    } catch (e) {
      const changed = e instanceof ApiError && e.status === 409 ? quoteIn(e) : null
      if (!changed) throw e
      take(changed, body.value)
      return 'changed'
    } finally {
      checking.value = false
    }
  }

  // ---------- the draft ----------
  const keep = () => { if (!placed.value) saveDraft(store(), key, draft.value) }
  watch(draft, keep, { deep: true })
  function startAgain() {
    dropDraft(store(), key)
    restored.value = false
    quote.value = null
    quotedFor.value = ''
    draft.value = start.value ? fillFrom(emptyDraft(), start.value) : emptyDraft()
  }
  onScopeDispose(() => { clearTimeout(timer); turn++ })

  return { draft, restored, start, loading, loadError, load, currency, quote, fresh, pricing, quoteFailed, price, sums, blocked, short, submit, sending: computed(() => checking.value || send.busy.value), placed, startAgain }
}

/** The 409s of a form that changed carry its new price. */
function quoteIn(e: ApiError): OrderQuote | null {
  const q = e.problem.extra?.quote
  return q && typeof q === 'object' && Array.isArray((q as OrderQuote).lines) ? (q as OrderQuote) : null
}
