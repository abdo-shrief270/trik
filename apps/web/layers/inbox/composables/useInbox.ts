import type { components } from '~/types/api'
import { isOlder, refreshedList } from '../utils/inbox'
import { mergeActivity, type ConversationPayment, type OrderEvent } from '../utils/orders'
import { lastSeenMessageId, mergeNotes, type Priority, type SnoozeChoice, type ViewFilters } from '../utils/tools'
import { humanAgentOpen, type TemplatePayload } from '../utils/templates'
import type { MediaFile } from '../utils/attachments'
import { dropUnsent, inTurn, keepUnsent, settleSent, unsentOf } from '../utils/drafts'

export type Conversation = components['schemas']['Conversation']
export type Message = components['schemas']['WhatsAppMessage'] & { local?: { state: 'sending' | 'failed'; key: string; text: string; force?: boolean; file?: MediaFile | null } }
export type Order = components['schemas']['Order']
export type Note = components['schemas']['InboxNote']

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

/**
 * Runs `fn` every `ms` while the tab is visible and live updates aren't flowing.
 */
function usePoll(fn: () => unknown, ms: number) {
  let timer: ReturnType<typeof setInterval> | undefined
  let last = Date.now()
  onMounted(() => {
    timer = setInterval(() => {
      if (document.visibilityState !== 'visible') return
      if (realtimeConnected.value || Date.now() - last < ms) return
      last = Date.now()
      fn()
    }, 1000)
  })
  onBeforeUnmount(() => clearInterval(timer))
}

/**
 * The conversation list for a set of filters (a queue, a tag, priorities, a search): cursor pages, refreshed every
 * 15 s without losing loaded pages.
 */
export function useConversationList(filters: Ref<ViewFilters>) {
  const items = ref<Conversation[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  /** The next page did not arrive: the rows stay, and asking again is one press (it is not asked for by scrolling). */
  const moreFailed = ref(false)

  async function page(cursor?: string) {
    const res = await call(useApi().GET('/inbox/conversations', {
      params: { ...inWorkspace(), query: { ...filters.value, per_page: 30, ...(cursor ? { cursor } : {}) } },
    }))
    return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
  }

  // Each (re)load has a number: an answer that arrives after a newer one was asked for is dropped (a slow search
  // must not overwrite the list of the search typed after it).
  let run = 0
  async function reload() {
    // A different filter or workspace: never show the previous list while the new one loads.
    const mine = ++run
    items.value = []
    next.value = null
    loading.value = true
    error.value = null
    moreFailed.value = false
    try {
      const r = await page()
      if (mine !== run) return
      items.value = r.data
      next.value = r.next
    } catch (e) {
      if (mine === run) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === run) loading.value = false
    }
  }

  async function loadMore() {
    if (!next.value || loading.value) return
    // another filter or workspace meanwhile: this page is not for the list on screen
    const mine = run
    loading.value = true
    moreFailed.value = false
    try {
      const r = await page(next.value)
      if (mine !== run) return
      items.value = [...items.value, ...r.data.filter((c) => !items.value.some((x) => x.id === c.id))]
      next.value = r.next
    } catch {
      if (mine === run) moreFailed.value = true
    } finally {
      if (mine === run) loading.value = false
    }
  }

  /** Background refresh: merge the first page into what's loaded (order by latest activity). */
  async function refresh() {
    const mine = run
    try {
      const r = await page()
      if (mine !== run) return
      items.value = refreshedList(r.data, items.value, filters.value.sort ?? 'newest', !!r.next)
    } catch {
      // A failed background refresh is not worth an error on screen; the next one will try again.
    }
  }

  function patchLocal(c: Conversation) {
    const i = items.value.findIndex((x) => x.id === c.id)
    if (i >= 0) items.value[i] = c
  }

  watch([() => JSON.stringify(filters.value), () => useSessionStore().workspaceId], reload, { immediate: true })
  usePoll(refresh, 15_000)
  // a conversation changed (new message, read, assigned, closed): refetch the loaded list once the burst settles
  const soon = settle(refresh)
  // (a wait that passed its response target, #231, moves in and out of the "Overdue" filter and gets its badge)
  onRealtime((e) => (e.type === 'conversation.updated' || e.type === 'conversation.snooze_ended' || e.type === 'conversation.response_overdue' || e.type === 'tags.updated' || e.type === 'resync') && soon())
  // an order moved on: its row says so, and it may have joined or left a list of one kind of orders
  onRealtime((e) => e.type === 'order.updated' && (!!filters.value.order || (!!e.contact_id && items.value.some((c) => c.contact?.id === e.contact_id))) && soon())

  return { items, hasMore: computed(() => !!next.value), loading, error, moreFailed, reload, loadMore, refresh, patchLocal }
}

/** One open conversation: messages (newest first, older pages on demand), sending, read state, orders. */
export function useConversation(id: Ref<string | null>) {
  const conversation = ref<Conversation | null>(null)
  const messages = ref<Message[]>([])
  const older = ref<string | null>(null)
  const loading = ref(false)
  const loadingOlder = ref(false)
  const error = ref<ApiError | null>(null)
  const orders = ref<Order[] | null>(null)
  const ordersHidden = ref(false)
  /** Internal notes of the loaded pages, newest first (each page of messages carries the notes of its time span). */
  const notes = ref<Note[]>([])

  /** What happened to the customer's orders, and what they were asked to pay, in the loaded pages (W1). */
  const orderEvents = ref<OrderEvent[]>([])
  const payments = ref<ConversationPayment[]>([])

  const path = (cid: string) => ({ ...inWorkspace(), path: { conversation: cid } })
  const unsentKey = (cid: string) => `${useSessionStore().user?.id}:${cid}`
  /** An answer about conversation `cid`: only for the screen while it is still the open one. */
  function show(cid: string, c: Conversation | undefined): Conversation | null {
    if (c && id.value === cid) conversation.value = c
    return c ?? null
  }

  async function fetchMessages(cid: string, cursor?: string) {
    const res = await call(useApi().GET('/inbox/conversations/{conversation}/messages', {
      params: { ...path(cid), query: { per_page: 40, ...(cursor ? { cursor } : {}) } },
    }))
    return { data: (res.data ?? []) as Message[], next: res.meta?.next_cursor ?? null, notes: res.notes ?? [], events: res.order_events ?? [], payments: res.payments ?? [] }
  }

  async function open(cid: string) {
    loading.value = true
    error.value = null
    orders.value = null
    try {
      const [c, m] = await Promise.all([
        call(useApi().GET('/inbox/conversations/{conversation}', { params: path(cid) })),
        fetchMessages(cid),
      ])
      if (id.value !== cid) return // switched away meanwhile
      conversation.value = c.data ?? null
      messages.value = [...unsentOf(unsentKey(cid)), ...m.data]
      older.value = m.next
      notes.value = m.notes
      orderEvents.value = m.events
      payments.value = m.payments
      void loadOrders(cid)
      if ((conversation.value?.unread_count ?? 0) > 0) void markRead(cid)
    } catch (e) {
      if (id.value === cid) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (id.value === cid) loading.value = false
    }
  }

  async function loadOlder() {
    const cid = id.value
    if (!cid || !older.value || loadingOlder.value) return
    loadingOlder.value = true
    try {
      const m = await fetchMessages(cid, older.value)
      if (id.value !== cid) return // another customer's chat is open by now
      messages.value = [...messages.value, ...m.data.filter((x) => !messages.value.some((y) => y.id === x.id))]
      older.value = m.next
      notes.value = [...notes.value, ...m.notes.filter((n) => !notes.value.some((x) => x.id === n.id))]
      orderEvents.value = [...orderEvents.value, ...m.events.filter((n) => !orderEvents.value.some((x) => x.id === n.id))]
      payments.value = [...payments.value, ...m.payments.filter((n) => !payments.value.some((x) => x.id === n.id))]
    } catch {
      // the button is still there to ask again
    } finally {
      if (id.value === cid) loadingOlder.value = false
    }
  }

  /** The time of a message that came late (WhatsApp delivers out of order at times): it belongs further up than the newest page. */
  let lateFrom: string | null = null

  /** Background refresh of the newest page: new messages and status changes (sent → delivered → read). */
  async function refresh() {
    const cid = id.value
    if (!cid || loading.value) return
    const late = lateFrom
    lateFrom = null
    try {
      const [c, m] = await Promise.all([call(useApi().GET('/inbox/conversations/{conversation}', { params: path(cid) })), fetchMessages(cid)])
      // read on up to where the late message belongs, when that is on the screen already (older pages bring it by themselves)
      const shownFrom = Date.parse(messages.value.at(-1)?.created_at ?? '')
      for (let pages = 1; late && m.next && pages < 10 && Date.parse(late) >= shownFrom && Date.parse(m.data.at(-1)?.created_at ?? '') >= Date.parse(late); pages++) {
        const more = await fetchMessages(cid, m.next)
        Object.assign(m, { next: more.next, data: [...m.data, ...more.data], notes: [...m.notes, ...more.notes], events: [...m.events, ...more.events], payments: [...m.payments, ...more.payments] })
      }
      if (id.value !== cid) return
      conversation.value = c.data ?? conversation.value
      const fresh = new Map(m.data.map((x) => [x.id, x]))
      const pending = messages.value.filter((x) => x.local)
      const kept = messages.value.filter((x) => !x.local && !fresh.has(x.id))
      messages.value = [...pending, ...m.data, ...kept.filter((x) => isOlder(x, m.data.at(-1)))]
      const from = m.next ? m.data.at(-1)?.created_at ?? null : null
      notes.value = mergeNotes(notes.value, m.notes, from)
      orderEvents.value = mergeActivity(orderEvents.value, m.events, from)
      payments.value = mergeActivity(payments.value, m.payments, from)
      if ((conversation.value?.unread_count ?? 0) > 0) void markRead(cid)
    } catch {
      lateFrom ??= late // try again next tick
    }
  }

  async function markRead(cid: string) {
    try {
      const res = await call(useApi().POST('/inbox/conversations/{conversation}/read', { params: path(cid) }))
      if (id.value === cid && res.data) conversation.value = res.data
      void useSessionStore().load() // the rail and switcher badges
    } catch {
      // not critical
    }
  }

  /**
   * Sends a reply: a text, or an uploaded file with the text as its caption. The message shows at once; the
   * Idempotency-Key is kept per message, so a retry after a network error can never send it twice. Messages to one
   * customer go one after the other (inTurn), in the order they were written.
   */
  async function send(text: string, key: string = crypto.randomUUID(), force = false, file: MediaFile | null = null): Promise<void> {
    const cid = id.value
    if (!cid) return
    // The newest message this person has seen: if a teammate (or an automation) answered after it, the API refuses
    // with 409 conversation-changed instead of sending a second answer on top (#63). `force` sends anyway.
    const seen = lastSeenMessageId(messages.value)
    const temp: Message = {
      id: `local-${key}`, direction: 'out', type: file ? file.sent_as : 'text', status: 'queued', created_at: new Date().toISOString(),
      // The contract leaves `content` open (the Cloud API object); these are the shapes the API stores.
      content: (file ? { type: file.sent_as, [file.sent_as]: { caption: text || null } } : { type: 'text', text: { body: text } }) as unknown as Message['content'],
      attachment: file, sent_by: useSessionStore().user?.id ?? null, local: { state: 'sending', key, text, force, file },
    }
    // Messenger and Instagram, after the 24 hours: a person may still answer for up to 7 days, and says so
    const w = conversation.value?.window
    const tag = w && !w.open && humanAgentOpen(w, Date.now()) ? { tag: 'human_agent' as const } : {}
    keepUnsent(unsentKey(cid), temp)
    messages.value = [temp, ...messages.value.filter((m) => m.id !== temp.id)]
    try {
      const params = { ...path(cid), header: { ...inWorkspace().header, 'Idempotency-Key': key } }
      const res = await inTurn(unsentKey(cid), () => call(useApi().POST('/inbox/conversations/{conversation}/messages', {
        params,
        body: { ...(file ? { type: 'media' as const, media: { file_id: file.id!, ...(text ? { caption: text } : {}) } } : { type: 'text' as const, text }), ...tag, ...(force ? { force: true } : seen && UUID.test(seen) ? { last_seen_message_id: seen } : {}) },
      })))
      dropUnsent(unsentKey(cid), temp.id)
      messages.value = settleSent(messages.value, temp.id!, res.data as Message | undefined)
    } catch (e) {
      const failed: Message = { ...temp, local: { state: 'failed', key, text, force, file } }
      keepUnsent(unsentKey(cid), failed)
      messages.value = messages.value.map((m) => (m.id === temp.id ? failed : m))
      throw e
    }
  }

  /**
   * Sends an approved template (the only thing WhatsApp allows once the 24-hour window has closed). The caller keeps
   * the Idempotency-Key across retries of the same template and values. Rate limits, network and gateway errors (and
   * a send still in progress under the same key) are retried here first, with the same key.
   */
  async function sendTemplate(template: TemplatePayload, key: string): Promise<void> {
    const cid = id.value
    if (!cid) return
    const res = await withRetry(async () => {
      try {
        return await call(useApi().POST('/inbox/conversations/{conversation}/messages', {
          params: { ...path(cid), header: { ...inWorkspace().header, 'Idempotency-Key': key } },
          body: { type: 'template', template },
        }))
      } catch (e) {
        // the first attempt is still running on the server: wait and ask again, like a rate limit
        if (e instanceof ApiError && e.code === 'idempotency-in-progress') throw new ApiError({ ...e.problem, status: 429 })
        throw e
      }
    })
    if (id.value === cid && res.data) {
      const sent = res.data as Message
      messages.value = [sent, ...messages.value.filter((m) => m.id !== sent.id)]
    }
  }

  /**
   * The server said the window has closed (409 window-closed) before our clock did: show it closed now, so the
   * composer offers templates, and refresh to get the server's view.
   */
  function markWindowClosed() {
    const c = conversation.value
    if (c?.window) conversation.value = { ...c, window: { ...c.window, open: false } }
    soon()
  }

  function discard(localId: string) {
    if (id.value) dropUnsent(unsentKey(id.value), localId)
    messages.value = messages.value.filter((m) => m.id !== localId)
  }

  async function update(body: { status?: 'open' | 'closed'; assignee_id?: string | null; expected_user_id?: string | null; priority?: Priority; tag_ids?: string[]; team_id?: string | null }, cid = id.value) {
    if (!cid) return null
    try {
      return show(cid, (await call(useApi().PATCH('/inbox/conversations/{conversation}', { params: path(cid), body }))).data)
    } catch (e) {
      // someone else has it by now (409 assignee-changed): show who
      const now = assigneeNow(e)
      if (now !== undefined && id.value === cid && conversation.value) conversation.value = { ...conversation.value, assignee_id: now }
      throw e
    }
  }

  /** Hide the conversation until a time (or a preset: tomorrow / next week at 9:00 where the workspace is). */
  async function snooze(choice: SnoozeChoice) {
    const cid = id.value
    if (!cid) return null
    return show(cid, (await call(useApi().POST('/inbox/conversations/{conversation}/snooze', { params: path(cid), body: choice }))).data)
  }
  async function unsnooze() {
    const cid = id.value
    if (!cid) return null
    return show(cid, (await call(useApi().DELETE('/inbox/conversations/{conversation}/snooze', { params: path(cid) }))).data)
  }

  /** An internal note (never sent to the customer). The key is kept by the caller across retries of the same note. */
  async function addNote(body: string, mentions: string[], key: string): Promise<void> {
    const cid = id.value
    if (!cid) return
    const res = await call(useApi().POST('/inbox/conversations/{conversation}/notes', {
      params: { ...path(cid), header: { ...inWorkspace().header, 'Idempotency-Key': key } },
      body: { body, mentions },
    }))
    if (id.value === cid && res.data) notes.value = [res.data, ...notes.value.filter((n) => n.id !== res.data.id)]
  }
  async function editNote(noteId: string, body: string, mentions: string[]): Promise<void> {
    const res = await call(useApi().PATCH('/inbox/notes/{note}', { params: { ...inWorkspace(), path: { note: noteId } }, body: { body, mentions } }))
    if (res.data) notes.value = notes.value.map((n) => (n.id === noteId ? res.data : n))
  }
  async function deleteNote(noteId: string): Promise<void> {
    await call(useApi().DELETE('/inbox/notes/{note}', { params: { ...inWorkspace(), path: { note: noteId } } }))
    notes.value = notes.value.filter((n) => n.id !== noteId)
  }

  async function loadOrders(cid: string) {
    // someone of the website chat, Messenger or Instagram who is no customer yet has no orders to ask for (409)
    if (conversation.value && !conversation.value.contact?.id) return void (orders.value = [])
    try {
      const res = await call(useApi().GET('/inbox/conversations/{conversation}/orders', { params: path(cid) }))
      if (id.value === cid) {
        orders.value = res.data ?? []
        ordersHidden.value = false
      }
    } catch (e) {
      if (id.value !== cid) return
      if (e instanceof ApiError && e.status === 403) ordersHidden.value = true
      if (ordersHidden.value || !orders.value) orders.value = [] // what is there stays there through a lost answer
    }
  }

  async function orderAction(order: Order, action: 'confirm' | 'cancel') {
    const p = { ...inWorkspace(), path: { order: order.id } }
    const res = action === 'confirm'
      ? await call(useApi().POST('/orders/{order}/confirm', { params: p }))
      : await call(useApi().POST('/orders/{order}/cancel', { params: p, body: {} }))
    const updated = (res as { data?: Order }).data
    if (updated && orders.value) orders.value = orders.value.map((o) => (o.id === updated.id ? updated : o))
    return updated
  }

  /** An order just created from this conversation: on the card at once (the live update follows). */
  function addOrder(order: Order) {
    orders.value = [order, ...(orders.value ?? []).filter((o) => o.id !== order.id)]
    ordersSoon()
  }

  watch(id, (cid) => {
    lateFrom = null
    conversation.value = null
    messages.value = []
    older.value = null
    notes.value = []
    orderEvents.value = []
    payments.value = []
    // what the chat before this one was waiting for no longer counts
    error.value = null
    loading.value = false
    loadingOlder.value = false
    if (cid) void open(cid)
  }, { immediate: true })
  // linked to a customer while the chat is open (or to another one): their orders, not what was asked before
  watch(() => [conversation.value?.id, conversation.value?.contact?.id ?? null] as const, ([cid, contact], [before, was]) => {
    if (cid && cid === before && contact !== was) void loadOrders(cid)
  })
  usePoll(refresh, 5_000)
  const soon = settle(refresh, 250)
  const ordersSoon = settle(() => id.value && loadOrders(id.value))
  // while hundreds of orders move at once (an import) they are not named one by one: now and then, in case one is this customer's
  useLive('orders', () => id.value && loadOrders(id.value), { gap: 15_000, poll: 0, when: () => !!conversation.value?.contact })
  onRealtime((e) => {
    if (e.type === 'resync') return soon()
    if ((e.type === 'conversation.updated' || e.type === 'conversation.response_overdue') && e.id === id.value) {
      if (e.type === 'conversation.updated' && e.late_message_at && (!lateFrom || Date.parse(e.late_message_at) < Date.parse(lateFrom))) lateFrom = e.late_message_at
      soon()
    }
    // a teammate wrote, changed or deleted a note here: the next page of messages carries the notes
    if ((e.type === 'note.created' || e.type === 'note.updated' || e.type === 'note.deleted') && e.conversation_id === id.value) soon()
    if (e.type === 'conversation.snooze_ended' && e.conversation_id === id.value) soon()
    if (e.type === 'tags.updated') soon()
    // sent, delivered, read or failed: the ticks of a message that is on the screen
    if (e.type === 'message.status' && messages.value.some((m) => e.ids.includes(m.id ?? ''))) soon()
    const contact = conversation.value?.contact?.id
    if ((e.type === 'order.updated' || e.type === 'confirmation.escalated' || e.type === 'review.unhappy') && contact && e.contact_id === contact) {
      ordersSoon()
      soon() // its line between the messages, and a payment's state
    }
    // a change request carries its order, not the contact: refetch when it is one of this customer's
    if (e.type === 'change_request.updated' && orders.value?.some((o) => o.id === e.order_id)) ordersSoon()
  })

  return {
    conversation, messages, notes, orderEvents, payments, loading, loadingOlder, error, orders, ordersHidden,
    hasOlder: computed(() => !!older.value),
    loadOlder, refresh, send, sendTemplate, markWindowClosed, discard, update, orderAction, addOrder,
    snooze, unsnooze, addNote, editNote, deleteNote,
    reloadOrders: () => ordersSoon(),
  }
}
