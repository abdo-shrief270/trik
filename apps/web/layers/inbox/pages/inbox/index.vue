<script setup lang="ts">
import type { Message, Note, Order } from '../../composables/useInbox'
import { useConversation, useConversationList } from '../../composables/useInbox'
import { useInboxCounts } from '../../composables/useInboxCounts'
import { useInboxPeople } from '../../composables/useInboxPeople'
import { useInboxSearch } from '../../composables/useInboxSearch'
import { bulkAct, useInboxTags, usePresence, useSavedViews, type BulkBody, type InboxView } from '../../composables/useInboxTools'
import { attachErrorKey, type MediaFile } from '../../utils/attachments'
import type { Collision } from '../../components/ChatComposer.vue'
import { quietFocus } from '../../utils/focus'
import { leaveByGoingBack, matchesConversation, messageView } from '../../utils/inbox'
import { ORDER_FILTERS, allowedOrder } from '../../utils/orders'
import { BULK_MAX, bulkSummary, clearedView, mentionIds, sameView, savableFilters, searchTerm, selectRange, stateFromView, untilLabel, viewFilters, viewFromQuery, viewQuery, type InboxChannel, type InboxViewState, type Priority, type SnoozeChoice } from '../../utils/tools'
import type { TemplatePayload } from '../../utils/templates'
import { resendConfirmation, useOpsError } from '../../../orders/composables/useOrderOps'

/**
 * The shared inbox (W1, W18, W19, X2, X3): views · conversations · chat · the customer and their order. State lives
 * in the URL (`viewQuery()`: ?f= queue and what narrows it, ?v= a saved view, ?c= conversation, ?p=customer | order),
 * so Back, a shared link and the side panel all land on the same view. What is searched for is never in it.
 *
 * From 1200 px all four columns show. Below it the views and the customer fold into drawers; on a phone one thing
 * shows at a time: the list, the chat, then the customer or a new order.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded, problem: permsProblem, refresh: askPerms } = usePermissions()
useHead({ title: () => `${t('nav.inbox')} · ${t('brand.name')}` })

const { enabled, optIn, loaded: featuresLoaded } = useFeatures()
const seesOrders = computed(() => can('orders.orders.view') && enabled('orders'))
const state = computed<InboxViewState>(() => {
  const s = viewFromQuery(route.query)
  // an order filter this person may not use is left out (the API would refuse the whole list) once that is known
  return s.order && permsLoaded.value && featuresLoaded.value ? { ...s, order: allowedOrder(s.order, { orders: seesOrders.value, risk: enabled('risk') }) } : s
})
const queue = computed(() => state.value.queue)
function setState(patch: Partial<InboxViewState>) {
  const next = { ...state.value, ...patch }
  const keep = next.queue === state.value.queue ? { c: route.query.c, p: route.query.p, v: route.query.v } : {}
  void router.replace({ query: { ...viewQuery(next), ...keep } })
}
const selected = computed(() => (typeof route.query.c === 'string' ? route.query.c : null))

// Search: what is typed narrows the loaded rows at once; once typing pauses (and it is 2 characters or more) the API
// searches names, phones and the last 180 days of messages.
const search = ref('')
const asked = useInboxSearch()
asked.value = null
const term = computed(() => searchTerm(search.value))
function setSearch(text: string) {
  search.value = text
  asked.value = searchTerm(text)?.q ?? null
}
function onSearch(value: string) {
  asked.value = searchTerm(value)?.q ?? null
  // another search is not the saved view any more
  if (route.query.v && asked.value !== (viewSearch.value ?? null)) void router.replace({ query: { ...route.query, v: undefined } })
}
const clearSearch = () => {
  setSearch('')
  onSearch('')
}
// A saved view in the address (?v=, from the side panel, a reload or Back): its search goes into the box, and leaves
// it with the view, unless something else was typed since.
const saved = useSavedViews()
const viewSearch = computed(() => {
  const view = typeof route.query.v === 'string' ? saved.views.value.find((v) => v.id === route.query.v) : null
  return view ? searchTerm(stateFromFilters(view.filters).q)?.q ?? null : undefined
})
watch(() => [route.query.v, viewSearch.value] as const, ([view, q], before) => {
  if (q !== undefined && (view !== before?.[0] || before?.[1] === undefined)) setSearch(q ?? '')
  else if (!view && before?.[1] && asked.value === before[1]) setSearch('')
}, { immediate: true })
const filters = computed(() => viewFilters(state.value, asked.value))
const list = useConversationList(filters)
/** The API's answer for what is in the box is on screen (else the loaded rows are narrowed locally meanwhile). */
const searched = computed(() => !!asked.value && asked.value === term.value?.q)
const shown = computed(() => (searched.value ? list.items.value : list.items.value.filter((c) => matchesConversation(c, search.value))))
const searchHint = computed(() => {
  if (!search.value.trim()) return undefined
  if (!term.value) return t('inbox.search.tooShort')
  // phones are masked for this person (#85): the API does not search numbers for them
  if (term.value.kind === 'phone' && permsLoaded.value && !can('contacts.pii.view')) return t('inbox.search.noPhone')
  if (term.value.shortPhone) return t('inbox.search.shortPhone')
  return t(term.value.kind === 'text' && !term.value.messages ? 'inbox.search.namesOnly' : 'inbox.search.scope')
})
watch(queue, () => {
  if (!route.query.v) setSearch('')
})
const chat = useConversation(selected)

// Team names for assignment and "sent by" (needs workspace.members.view; agents fall back to "teammate").
const { members, nameOf } = useInboxPeople()
const people = computed(() => members.value.filter((m) => m.user_id && m.name).map((m) => ({ id: m.user_id as string, name: m.name as string })))

// Mentions and the other notifications: the panel beside the rail, or its own page on a phone (X5). An older link
// (?mentions=1) opens it too.
const { total: newsCount, mentions: mentionCount } = useNotificationCount()
const news = useNotificationsPanel()
function openNews(kind?: 'mention', replace = false) {
  if (md.value) news.show(kind)
  else void navigateTo({ path: '/notifications', query: kind ? { kind } : {} }, { replace })
}
const md = useBreakpoint('md')
onMounted(() => {
  if (route.query.mentions !== '1') return
  if (md.value) void router.replace({ query: { ...route.query, mentions: undefined } })
  openNews('mention', true)
})

// Tags, the workspace's clock (snooze times), filters and saved views.
const { tags, reload: reloadTags } = useInboxTags()
const { timeZone } = useWorkspaceSettings()
const confirm = useConfirm()
const filtersOpen = ref(false)
// Teams (#84): the filter, the row's team and "move to a team". Empty for someone who can't see teams.
const { teams, nameOf: teamNameOf } = useTeams()
// Numbers (#267): with more than one connected, a filter and a coloured marker on each conversation.
const { active: waNumbers, byId: numberById } = useWhatsAppNumbers()
const manyNumbers = computed(() => waNumbers.value.length > 1)
const numberLabel = (id: string) => {
  const n = numberById(id)
  return n ? n.label?.trim() || n.display_phone_number || n.external_id || t('inbox.number.one') : t('inbox.number.one')
}
// The other channels, where they are turned on (WP26).
const channels = computed<InboxChannel[]>(() => (['instagram', 'messenger', 'webchat'] as const).filter((c) => optIn(c)))
const showComments = computed(() => can('channels.comments.view') && (optIn('instagram') || optIn('messenger')))
const activeView = computed(() => saved.views.value.find((v) => sameView(v, filters.value))?.id ?? null)
function applyView(v: InboxView) {
  const { state: next, q } = stateFromView(v)
  setSearch(q)
  void router.replace({ query: { ...viewQuery({ ...clearedView(next), ...next }), v: v.id } })
}
const viewError = (e: unknown) => (e instanceof ApiError && (e.code === 'view-exists' || e.code === 'too-many-views') ? t(`inbox.views.errors.${e.code}`) : explain(e))
async function saveView(name: string) {
  try {
    await saved.create(name, savableFilters(filters.value), filters.value.sort ?? 'newest')
    toast.success(t('inbox.views.savedDone', { name }) + (state.value.channel?.length ? ` ${t('inbox.views.noChannel')}` : ''))
    return null
  } catch (e) {
    return viewError(e)
  }
}
async function renameView(id: string, name: string) {
  try {
    await saved.rename(id, name)
    return null
  } catch (e) {
    return viewError(e)
  }
}
async function removeView(v: InboxView) {
  if (!(await confirm({ title: t('inbox.views.deleteTitle', { name: v.name }), body: t('inbox.views.deleteBody'), confirmLabel: t('inbox.views.deleteYes'), tone: 'danger' }))) return
  try {
    await saved.remove(v.id)
  } catch (e) {
    toast.error(explain(e))
  }
}
// What narrows the queue, as chips that can be taken off one by one.
const applied = computed(() => [
  ...(state.value.unread ? [{ id: 'unread', label: t('inbox.unreadOnly') }] : []),
  ...(state.value.priority.length ? [{ id: 'priority', label: state.value.priority.map((p) => t(`inbox.priority.${p}`)).join(locale.value === 'ar' ? '، ' : ', ') }] : []),
  ...(state.value.tag ? [{ id: 'tag', label: tags.value.find((x) => x.id === state.value.tag)?.name ?? t('inbox.tags.one') }] : []),
  ...(state.value.team ? [{ id: 'team', label: state.value.team === 'none' ? t('inbox.team.none') : teamNameOf(state.value.team) ?? t('inbox.team.one') }] : []),
  ...(state.value.overdue ? [{ id: 'overdue', label: t('inbox.due.filter') }] : []),
  ...(state.value.number ? [{ id: 'number', label: numberLabel(state.value.number) }] : []),
  ...(state.value.channel?.length ? [{ id: 'channel', label: state.value.channel.map((c) => t(`inbox.channel.${c}`)).join(locale.value === 'ar' ? '، ' : ', ') }] : []),
  ...(state.value.assignee && queue.value !== 'mine' && queue.value !== 'unassigned' ? [{ id: 'assignee', label: nameOf(state.value.assignee) ?? t('inbox.teammate') }] : []),
  ...(state.value.order ? [{ id: 'order', label: t(`inbox.byOrder.${state.value.order}`) }] : []),
  ...(state.value.sort ? [{ id: 'sort', label: t(`inbox.sort.${state.value.sort}`) }] : []),
])
const DROP: Record<string, Partial<InboxViewState>> = {
  unread: { unread: false }, priority: { priority: [] }, team: { team: null }, overdue: { overdue: false }, number: { number: null }, tag: { tag: null }, channel: { channel: [] }, assignee: { assignee: null }, order: { order: null }, sort: { sort: null },
}
const dropFilter = (id: string) => setState(DROP[id] ?? {})
// The side panel's numbers, also in the order filter and the phone's chips.
const { counts, changed: countsChanged } = useInboxCounts()
const orderChoices = computed(() => (seesOrders.value ? ORDER_FILTERS.filter((o) => o !== 'high_risk' || enabled('risk')) : []).map((id) => ({ id: id as string, label: t(`inbox.byOrder.${id}`), count: id === 'none' ? undefined : counts.value?.orders?.[id] })))
const clearFilters = () => setState(clearedView(state.value))

// Keep the open conversation's row up to date (read, assignment, status).
watch(() => chat.conversation.value, (c) => c && list.patchLocal(c))

function explain(e: unknown) {
  if (!(e instanceof ApiError)) return t('errors.generic')
  const specific = `inbox.errors.${e.code}`
  return t(specific) !== specific ? t(specific) : t(problemMessageKey(e.problem))
}

// The window closed while the page was open (our clock hadn't caught up): show the templates instead.
const justClosed = ref<string | null>(null)
watch(selected, () => (justClosed.value = null))

// Someone else answered while this person was writing (409 conversation-changed): show their reply and ask.
const collision = ref<Collision | null>(null)
watch(selected, () => (collision.value = null))
const presence = usePresence(selected)

async function send(text: string, file: MediaFile | null = null, key: string = crypto.randomUUID(), force = false) {
  const to = selected.value
  const name = chat.conversation.value?.contact?.name
  try {
    await chat.send(text, key, force, file)
    void list.refresh()
  } catch (e) {
    // Another customer's chat is open by now: nothing of this message may show there. It waits in its own chat as
    // "Not sent", with "Try again".
    if (selected.value !== to) {
      toast.error(name ? t('inbox.notSentTo', { name: isolate(name) }) : explain(e))
      return
    }
    if (e instanceof ApiError && e.code === 'conversation-changed') {
      // not sent: the text goes back to the box, under the reply that got there first
      chat.discard(`local-${key}`)
      const newer = e.problem.message as Message | undefined
      collision.value = {
        text,
        file,
        by: nameOf(newer?.sent_by),
        preview: newer ? messageView(newer.type ?? 'text', newer.content as Record<string, unknown> | null).text : null,
      }
      void chat.refresh()
      return
    }
    if (e instanceof ApiError && e.code === 'window-closed') {
      // the text can't go out now: it stays as "Not sent" (they may write again), and the templates take its place
      justClosed.value = selected.value
      chat.markWindowClosed()
      return
    }
    const refused = e instanceof ApiError ? attachErrorKey(e.code) : null
    toast.error(refused ? t(refused) : explain(e))
  }
}

async function sendTemplate(template: TemplatePayload, key: string) {
  await chat.sendTemplate(template, key)
  justClosed.value = null
  void list.refresh()
}
function sendAnyway(text: string, file: MediaFile | null) {
  collision.value = null
  if (text.trim() || file) void send(text, file, crypto.randomUUID(), true)
}
function reviewFirst() {
  collision.value = null
  chatView.value?.toBottom()
  chatView.value?.focusComposer()
}
function windowClosedNow() {
  justClosed.value = selected.value
  chat.markWindowClosed()
}

// Notes: the same Idempotency-Key when the same note is tried again after a failure.
let noteAttempt: { body: string; key: string } | null = null
async function saveNote(body: string, mentions: string[]) {
  const key = noteAttempt?.body === body ? noteAttempt.key : crypto.randomUUID()
  noteAttempt = { body, key }
  try {
    await chat.addNote(body, mentions, key)
    noteAttempt = null
    return true
  } catch (e) {
    toast.error(explain(e))
    return false
  }
}
async function editNote(note: Note, body: string) {
  try {
    await chat.editNote(note.id, body, mentionIds(body, people.value, note.mentions))
    return true
  } catch (e) {
    toast.error(explain(e))
    return false
  }
}
async function removeNote(note: Note) {
  if (!(await confirm({ title: t('inbox.notes.deleteTitle'), body: t('inbox.notes.deleteBody'), confirmLabel: t('inbox.notes.delete'), tone: 'danger' }))) return
  try {
    await chat.deleteNote(note.id)
  } catch (e) {
    toast.error(explain(e))
  }
}

// Priority, tags and snooze of the open conversation.
async function setPriority(priority: Priority) {
  try {
    await chat.update({ priority })
    toast.success(t('inbox.priority.done', { priority: t(`inbox.priority.${priority}`) }))
  } catch (e) {
    toast.error(explain(e))
  }
}
async function setTags(tag_ids: string[]) {
  try {
    await chat.update({ tag_ids })
    toast.success(t('inbox.tags.done'))
  } catch (e) {
    toast.error(explain(e))
  }
}
async function snooze(choice: SnoozeChoice) {
  try {
    const c = await chat.snooze(choice)
    toast.success(t('inbox.snooze.done', { until: untilLabel(c?.snoozed_until, locale.value, timeZone.value) }))
    void list.refresh()
    countsChanged()
  } catch (e) {
    toast.error(explain(e))
  }
}
async function unsnooze() {
  try {
    await chat.unsnooze()
    toast.success(t('inbox.snooze.woken'))
    void list.refresh()
    countsChanged()
  } catch (e) {
    toast.error(explain(e))
  }
}

// Bulk actions: tick rows (the "Select" button or X; Shift+click ticks the rows in between), then one request.
const selecting = ref(false)
const picked = ref<string[]>([])
let anchor: string | null = null
/** `ids`: the rows as they are on screen, so Shift+click never ticks one that is still waiting to be shown. */
function toggleRow(id: string, shift: boolean, ids: string[] = shown.value.map((c) => c.id as string)) {
  if (shift && anchor && picked.value.includes(anchor)) picked.value = [...new Set([...picked.value, ...selectRange(ids, anchor, id)])].slice(0, BULK_MAX)
  else picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id].slice(0, BULK_MAX)
  anchor = id
}
function stopSelecting() {
  selecting.value = false
}
watch(selecting, (on) => {
  if (on) return
  picked.value = []
  anchor = null
})
watch(() => JSON.stringify(filters.value), () => (picked.value = []))
const busyBulk = ref(false)
let bulkAttempt: { payload: string; key: string } | null = null
async function runBulk(action: Omit<BulkBody, 'conversation_ids'>) {
  if (busyBulk.value || !picked.value.length) return
  const body = { ...action, conversation_ids: picked.value } as BulkBody
  const payload = JSON.stringify(body)
  const key = bulkAttempt?.payload === payload ? bulkAttempt.key : crypto.randomUUID()
  bulkAttempt = { payload, key }
  busyBulk.value = true
  try {
    const s = bulkSummary(await bulkAct(body, key))
    bulkAttempt = null
    const n = (x: number) => formatNumber(x, locale.value)
    const lines = [t('inbox.bulk.result.done', { n: n(s.done) })]
    if (s.unchanged) lines.push(t('inbox.bulk.result.unchanged', { n: n(s.unchanged) }))
    if (s.notFound) lines.push(t('inbox.bulk.result.notFound', { n: n(s.notFound) }))
    for (const [code, count] of Object.entries(s.errors)) lines.push(t('inbox.bulk.result.failed', { n: n(count), reason: t(`inbox.errors.${code}`) !== `inbox.errors.${code}` ? t(`inbox.errors.${code}`) : t('inbox.bulk.result.refused') }))
    const message = lines.join(locale.value === 'ar' ? '، ' : ', ')
    if (s.failed || s.notFound) toast.info(message)
    else toast.success(message)
    stopSelecting()
    void list.refresh()
    void chat.refresh()
    void session.load()
    countsChanged()
  } catch (e) {
    // a definite refusal: the next try is a new request; a network or gateway failure keeps the key
    if (e instanceof ApiError && e.status >= 400 && e.status < 500 && e.status !== 429) bulkAttempt = null
    toast.error(explain(e))
  } finally {
    busyBulk.value = false
  }
}

function retry(m: Message) {
  // a reply sent "anyway" over a teammate's (409 conversation-changed) stays forced when it is tried again
  if (m.local) void send(m.local.text, m.local.file ?? null, m.local.key, m.local.force === true)
}

/** The choice that is still on its way. */
let choosing: { cid: string; userId: string | null } | null = null
async function assign(userId: string | null) {
  const c = chat.conversation.value
  if (!c?.id) return
  const [cid, before] = [c.id, choosing]
  const mine = choosing = { cid, userId }
  const set = (expected: string | null) => chat.update({ assignee_id: userId, expected_user_id: expected }, cid)
  try {
    // who this screen shows it with: when that isn't true any more, nothing changes and the person hears who has it
    await set(c.assignee_id ?? null).catch((e: unknown) => {
      // picked again before the first pick was answered: who has it now is this person's own first pick, not a surprise
      if (before?.cid === cid && assigneeNow(e) === before.userId) return set(before.userId)
      throw e
    })
    toast.success(userId ? t('inbox.assignedTo', { name: nameOf(userId) ?? t('inbox.teammate') }) : t('inbox.unassignedDone'))
    void session.load()
    countsChanged()
  } catch (e) {
    const now = assigneeNow(e)
    if (now === undefined) return void toast.error(explain(e))
    toast.error(now === null ? t('inbox.assigneeChanged.nobody') : now === session.user?.id ? t('inbox.assigneeChanged.you') : t('inbox.assigneeChanged.person', { name: nameOf(now) ?? t('inbox.teammate') }))
    void session.load()
    countsChanged()
  } finally {
    if (choosing === mine) choosing = null
  }
}

// Move the conversation to a team's queue (#84). Unassigned, it goes through that team's assignment.
async function moveTeam(teamId: string | null) {
  try {
    await chat.update({ team_id: teamId })
    toast.success(teamId ? t('inbox.team.moved', { name: teamNameOf(teamId) ?? t('inbox.team.one') }) : t('inbox.team.removed'))
  } catch (e) {
    toast.error(explain(e))
  }
}

async function setStatus(status: 'open' | 'closed') {
  try {
    await chat.update({ status })
    toast.success(status === 'closed' ? t('inbox.closedDone') : t('inbox.reopenedDone'))
    void list.refresh()
    countsChanged()
  } catch (e) {
    toast.error(explain(e))
  }
}

// Orders: confirm at once, cancel after a question.
const busyOrder = ref<{ id: string; action: 'confirm' | 'cancel' | 'resend' } | null>(null)
const explainOps = useOpsError()
const cancelling = ref<Order | null>(null)
const cancelOpen = computed({ get: () => !!cancelling.value, set: (v) => { if (!v) cancelling.value = null } })

async function orderAction(order: Order, action: 'confirm' | 'cancel' | 'resend') {
  if (busyOrder.value) return
  if (action === 'cancel' && cancelling.value?.id !== order.id) {
    cancelling.value = order
    return
  }
  cancelling.value = null
  busyOrder.value = { id: order.id, action }
  try {
    if (action === 'resend') {
      // The confirmation message again, now (#105): the key is per click, the API sends at most one.
      const result = await resendConfirmation(order.id)
      if (result === 'sent') toast.success(t('ops.next.resent', { n: orderNo(order.number) }))
      else if (result === 'skipped') toast.info(t('ops.next.resendSkipped'))
      else toast.error(explainOps(new ApiError({ status: 409, code: result.code })))
      chat.reloadOrders()
      return
    }
    await chat.orderAction(order, action)
    toast.success(t(action === 'confirm' ? 'order.confirmedDone' : 'order.cancelledDone', { n: orderNo(order.number) }))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busyOrder.value = null
  }
}

// "New order" for this customer (#112, W19): in the end panel, a drawer or the phone's screen (?p=order); N opens it.
const canCreateOrder = computed(() => can('orders.orders.create') && !chat.ordersHidden.value && !!chat.conversation.value?.contact?.id)
function openCreate() {
  if (!canCreateOrder.value) return false
  if (view.value !== 'order') void router.push({ query: { ...route.query, p: 'order' } })
}
// Another workspace: none of these ids (chat, tag, team, number, view) exist there. Never a chat of the last one.
watch(() => session.workspaceId, (id, was) => {
  if (!id || !was) return
  setSearch('')
  stopSelecting()
  void router.replace({ query: { f: queue.value } })
})

// Leaving a view that was opened from the one before it (list → chat → customer) steps back in history, so the
// browser's Back button is not left with a second copy of the same view; a view opened from a link is replaced.
function leave(query: Record<string, string | undefined>) {
  const to = { query: { ...route.query, ...query } }
  if (leaveByGoingBack(window.history.state?.back, router.resolve(to).fullPath)) router.back()
  else void router.replace(to)
}
/** The phone's back arrow: the list again. */
function close() {
  leave({ c: undefined, p: undefined })
}
/** Esc closes the chat, unless it just closed something inside it (a dialog, a menu, the / list). */
function onEscape(e: KeyboardEvent) {
  if (e.defaultPrevented || (e.target as HTMLElement | null)?.closest?.('dialog,[role="dialog"],[role="menu"]')) return
  close()
}

type View = 'list' | 'chat' | 'customer' | 'order'
const desk = useMediaQuery(FRAME_QUERY.desk)
const view = computed<View>(() => (!selected.value ? 'list' : route.query.p === 'customer' ? 'customer' : route.query.p === 'order' ? 'order' : 'chat'))
const ordering = computed(() => view.value === 'order' && canCreateOrder.value)
const loadedChat = computed(() => (permsLoaded.value && chat.conversation.value ? chat.conversation.value : null))
function openCustomer() {
  void router.push({ query: { ...route.query, p: 'customer' } })
}
const closePanel = () => leave({ p: undefined })
/** The folded end panel (768 to 1199 px) follows the address: ?p=customer or ?p=order. On a phone they are screens. */
const asideOpen = computed({
  get: () => md.value && !desk.value && (view.value === 'customer' || view.value === 'order'),
  set: (open: boolean) => {
    if (open || !md.value || desk.value) return
    if (view.value === 'customer' || view.value === 'order') closePanel()
  },
})
const sideOpen = ref(false)
watch(view, (v, was) => v === 'chat' && was !== 'list' && !md.value && nextTick(() => chatView.value?.toBottom()))

// Where one view replaces another (a phone), the keyboard and screen readers follow: focus goes to the new view's
// back button, or back in the list to the conversation that was open.
const root = ref<HTMLElement | null>(null)
const lastOpen = ref<string | null>(null)
watch(selected, (_, was) => (lastOpen.value = was ?? lastOpen.value))
function focusView(v: View) {
  const el = v === 'list'
    ? (lastOpen.value && root.value?.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(lastOpen.value)}"]`)) || root.value?.querySelector<HTMLElement>('[data-view-focus="list"]')
    : root.value?.querySelector<HTMLElement>(`[data-view-focus="${v}"]`)
  quietFocus(el)
}
watch(view, (v, was) => !md.value && v !== was && nextTick(() => focusView(v)))
// The chat arrives after its outline: the outline's back button had focus and is gone.
watch(() => chat.conversation.value?.id, (id) => id && !md.value && nextTick(() => (document.activeElement === document.body || !document.activeElement) && focusView(view.value)))
// The new order is a column beside the chat, or a drawer on a tablet: the keyboard goes there with it (once it is
// open), and back to the reply.
watch(ordering, (on) => {
  if (!md.value) return
  requestAnimationFrame(() => {
    if (on) quietFocus(document.querySelector<HTMLElement>('[data-order-form] [data-order-title]'))
    else if (!document.activeElement || document.activeElement === document.body) chatView.value?.focusComposer()
  })
})
async function noteFromPanel() {
  closePanel()
  await nextTick()
  setTimeout(() => chatView.value?.focusNote(), 50)
}
/** The customer was blocked, flagged or merged from the panel: the row, the chat and the orders follow. */
function customerChanged() {
  void list.refresh()
  void chat.refresh()
  chat.reloadOrders()
}

// Keyboard: J / K move through the conversations (Enter opens the focused one), R goes to the reply box, / to the
// search box. Listed in the shortcuts sheet (`?`).
const chatView = ref<{ toBottom: () => void; focusComposer: () => void; focusNote: () => unknown; openTool: (tool: 'snooze' | 'priority' | 'tags') => unknown } | null>(null)
const listView = ref<{ move: (delta: 1 | -1) => unknown; focusSearch: () => false | undefined } | null>(null)
/** The chat is on screen (always from 768 px). */
const chatShown = computed(() => !!chatView.value && (md.value || view.value === 'chat'))
useShortcuts({
  j: () => (listView.value && shown.value.length ? void listView.value.move(1) : false),
  k: () => (listView.value && shown.value.length ? void listView.value.move(-1) : false),
  r: () => (chatShown.value ? chatView.value!.focusComposer() : false),
  n: () => openCreate(),
  // the open conversation: M a note for the team, E close it, S snooze, T tags, P priority
  m: () => (chatShown.value ? void chatView.value!.focusNote() : false),
  e: () => (chatView.value && can('inbox.conversations.reply') && chat.conversation.value?.status === 'open' ? void setStatus('closed') : false),
  s: () => (chatShown.value ? (chatView.value!.openTool('snooze') as false | undefined) : false),
  t: () => (chatShown.value ? (chatView.value!.openTool('tags') as false | undefined) : false),
  p: () => (chatShown.value ? (chatView.value!.openTool('priority') as false | undefined) : false),
  // X ticks the focused conversation (as on the board)
  x: () => {
    if (!can('inbox.conversations.reply')) return false
    const id = (document.activeElement as HTMLElement | null)?.dataset?.conversation ?? selected.value
    if (!id || !shown.value.some((c) => c.id === id)) return false
    selecting.value = true
    toggleRow(id, false)
  },
  '/': () => listView.value?.focusSearch() ?? false,
})
const canReply = computed(() => can('inbox.conversations.reply'))
const filterProps = computed(() => ({
  state: state.value, tags: tags.value, teams: teams.value, numbers: manyNumbers.value ? waNumbers.value : [], channels: channels.value, people: people.value,
  orders: orderChoices.value, views: saved.views.value, activeView: activeView.value, saveView, renameView, wide: desk.value,
}))
const canMoveTeam = computed(() => canReply.value && (can('inbox.conversations.assign') || !chat.conversation.value?.assignee_id || chat.conversation.value.assignee_id === session.user?.id))
const panelProps = computed(() => ({
  conversation: loadedChat.value!,
  orders: chat.orders.value,
  ordersHidden: chat.ordersHidden.value,
  canConfirm: can('orders.orders.confirm'),
  canUpdate: can('orders.orders.update'),
  canCreateOrder: canCreateOrder.value,
  canReply: canReply.value,
  canNote: can('inbox.notes.create'),
  busyOrder: busyOrder.value,
  teams: teams.value,
  canMoveTeam: canMoveTeam.value,
  nameOf,
  notes: chat.notes.value,
  people: people.value,
  tags: tags.value,
  canManageTags: can('inbox.tags.manage'),
}))
const panelEvents = { orderAction, back: closePanel, createOrder: openCreate, team: moveTeam, tagIds: setTags, tagsCreated: reloadTags, addNote: noteFromPanel, changed: customerChanged }
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" flush :side-label="t('inbox.side.label')" :aside-label="t('inbox.customerInfo')">
    <template #side><InboxSidePanel /></template>

    <div ref="root" class="flex min-h-0 flex-1">
      <InboxList
        v-show="md || view === 'list'"
        ref="listView"
        v-model:search="search"
        v-model:selecting="selecting"
        v-model:filters-open="filtersOpen"
        :state="state"
        :items="shown"
        :loaded="list.items.value.length"
        :loading="list.loading.value"
        :error="list.error.value"
        :more-failed="list.moreFailed.value"
        :has-more="list.hasMore.value"
        :searched="searched"
        :search-hint="searchHint"
        :highlight="search.trim() ? (term?.q ?? search.trim()) : null"
        :selected="selected"
        :picked="picked"
        :busy-bulk="busyBulk"
        :applied="applied"
        :members="members"
        :name-of="nameOf"
        :team-name-of="teamNameOf"
        :number-of="(id) => (manyNumbers ? numberById(id) : null)"
        :tags="tags"
        :teams="teams"
        :channels="channels"
        :orders="orderChoices"
        :counts="counts"
        :time-zone="timeZone"
        :mention-count="mentionCount"
        :news-count="newsCount"
        :comments="showComments"
        :can-reply="canReply"
        :can-assign-others="can('inbox.conversations.assign')"
        :can-manage-tags="can('inbox.tags.manage')"
        :heading-tag="md || view === 'list' ? 'h1' : 'h2'"
        :explain="explain"
        @search="onSearch"
        @change="setState"
        @drop="dropFilter"
        @clear-filters="clearFilters"
        @clear-search="clearSearch"
        @reload="list.reload()"
        @more="list.loadMore()"
        @toggle="toggleRow"
        @all="picked = shown.slice(0, BULK_MAX).map((c) => c.id as string)"
        @bulk="runBulk"
        @tags-created="reloadTags"
        @side="sideOpen = true"
        @mentions="openNews()"
      >
        <template #filters><InboxFiltersSheet v-if="md" v-model="filtersOpen" v-bind="filterProps" @change="setState" @apply="applyView" @remove="removeView" @clear="clearFilters" /></template>
      </InboxList>
      <InboxFiltersSheet v-if="!md" v-model="filtersOpen" sheet v-bind="filterProps" @change="setState" @apply="applyView" @remove="removeView" @clear="clearFilters" />

      <!-- Chat -->
      <template v-if="selected">
        <!-- Loading: a chat's outline (header, a few bubbles, the reply box) -->
        <div v-if="chat.conversation.value ? !loadedChat && !permsProblem : chat.loading.value" class="flex min-w-0 flex-1 flex-col" aria-busy="true">
          <div class="flex min-h-topbar items-center gap-2.5 border-b border-line px-2.5 md:px-3.5">
            <UiButton class="md:hidden" data-view-focus="chat" icon="arrowStart" :label="t('inbox.backToList')" variant="ghost" @click="close" />
            <component :is="md ? 'h2' : 'h1'" class="sr-only">{{ t('inbox.loadingChat') }}</component>
            <UiSkeleton class="size-8 !rounded-pill" /><div class="space-y-1.5"><UiSkeleton class="h-3.5 w-32" /><UiSkeleton class="h-3 w-24" /></div>
          </div>
          <UiSkeletonRows class="flex-1 px-3.5 py-4" shape="chat" :rows="5" />
          <div class="border-t border-line px-3.5 py-3"><UiSkeleton class="h-20 w-full" /></div>
        </div>
        <div v-else-if="chat.error.value" class="flex min-w-0 flex-1 items-center justify-center">
          <UiErrorState :message="explain(chat.error.value)" :request-id="chat.error.value.problem.requestId" no-retry>
            <UiButton variant="secondary" @click="close"><UiIcon name="arrowStart" :size="16" />{{ t('inbox.backToList') }}</UiButton>
          </UiErrorState>
        </div>
        <!-- the chat is here, but not what this person may do in it: never an empty screen (it is asked again by itself too) -->
        <div v-else-if="permsProblem && !loadedChat" class="flex min-w-0 flex-1 items-center justify-center" data-chat-permissions>
          <UiErrorState :message="explain(new ApiError(permsProblem))" :request-id="permsProblem.requestId" @retry="askPerms()">
            <UiButton class="md:hidden" variant="secondary" @click="close"><UiIcon name="arrowStart" :size="16" />{{ t('inbox.backToList') }}</UiButton>
          </UiErrorState>
        </div>
        <template v-else-if="loadedChat">
          <ChatView
            v-show="md || view === 'chat'"
            ref="chatView"
            :heading-tag="!md && view === 'chat' ? 'h1' : 'h2'"
            :conversation="loadedChat"
            :messages="chat.messages.value"
            :notes="chat.notes.value"
            :order-events="chat.orderEvents.value"
            :payments="chat.payments.value"
            :tags="tags"
            :can-manage-tags="can('inbox.tags.manage')"
            :presence="presence.others.value"
            :collision="collision"
            :time-zone="timeZone"
            :save-note="saveNote"
            :edit-note="editNote"
            :has-older="chat.hasOlder.value"
            :loading-older="chat.loadingOlder.value"
            :orders="chat.orders.value"
            :members="members"
            :can="can"
            :busy-order="busyOrder"
            :can-create-order="canCreateOrder"
            :just-closed="justClosed === selected"
            :send-template="sendTemplate"
            @keydown.esc="onEscape"
            @back="close"
            @customer="openCustomer"
            @send="(text, file) => send(text, file)"
            @retry="retry"
            @discard="chat.discard($event.id!)"
            @older="chat.loadOlder()"
            @assign="assign"
            @status="setStatus"
            @priority="setPriority"
            @tags="setTags"
            @snooze="snooze"
            @unsnooze="unsnooze"
            @remove-note="removeNote"
            @typing="presence.setTyping($event)"
            @send-anyway="sendAnyway"
            @review="reviewFirst"
            @window-closed="windowClosedNow"
            @tags-created="reloadTags"
            @order-action="orderAction"
            @create-order="openCreate"
          />
          <!-- a phone: the customer, or a new order, is the whole screen -->
          <div v-if="!md && (view === 'customer' || view === 'order')" class="relative min-w-0 flex-1 overflow-y-auto bg-surface-page">
            <ChatOrderForm v-if="ordering" :key="loadedChat.id" page :orders="chat.orders.value" :conversation="loadedChat" @created="chat.addOrder($event)" @close="closePanel" />
            <CustomerPanel v-else page heading-tag="h1" v-bind="panelProps" v-on="panelEvents" />
          </div>
        </template>
      </template>
      <section v-else class="flex flex-1 items-center justify-center max-md:hidden">
        <UiEmptyState icon="inbox" centered :title="t('inbox.pick.title')" :body="t('inbox.pick.body')" />
      </section>

      <UiModal v-model="cancelOpen" :title="t('order.cancelTitle', { n: orderNo(cancelling?.number) })" size="sm">
        <p class="leading-relaxed text-muted">{{ t('order.cancelBody') }}</p>
        <template #footer>
          <UiButton variant="secondary" @click="cancelling = null">{{ t('order.keep') }}</UiButton>
          <UiButton variant="danger" @click="cancelling && orderAction(cancelling, 'cancel')">{{ t('order.cancelYes') }}</UiButton>
        </template>
      </UiModal>
    </div>

    <template v-if="md && loadedChat" #aside>
      <ChatOrderForm v-if="ordering" :key="loadedChat.id" :orders="chat.orders.value" :conversation="loadedChat" @created="chat.addOrder($event)" @close="closePanel" />
      <CustomerPanel v-else :closable="!desk" v-bind="panelProps" v-on="panelEvents" />
    </template>
  </UiFrame>
</template>
