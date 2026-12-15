<script setup lang="ts">
import type { Message, Note, Order } from '../../composables/useInbox'
import { useConversation, useConversationList } from '../../composables/useInbox'
import { bulkAct, useInboxTags, useMentionCount, usePresence, useSavedViews, type BulkBody, type InboxMention, type InboxView } from '../../composables/useInboxTools'
import type { Collision } from '../../components/ChatComposer.vue'
import { leaveByGoingBack, matchesConversation, messageView } from '../../utils/inbox'
import { BULK_MAX, bulkSummary, isInboxQueue, mentionIds, narrowingCount, parsePriorities, sameFilters, searchTerm, selectRange, stateFromFilters, untilLabel, viewFilters, type InboxQueue, type InboxViewState, type Priority, type SnoozeChoice } from '../../utils/tools'
import type { TemplatePayload } from '../../utils/templates'
import { resendConfirmation, useOpsError } from '../../../orders/composables/useOrderOps'

// The shared inbox: queues and filters · conversations · chat · customer and orders. State lives in the URL
// (?f= queue, ?tag=, ?pr= priorities, ?team= a team or `none`, ?od=1 past the response target, ?c= conversation,
// ?p=customer, ?mentions=1).
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
useHead({ title: () => `${t('nav.inbox')} · ${t('brand.name')}` })

// The view: a queue (?f=), narrowed by a tag (?tag=), priorities (?pr=) and "unread only".
const queue = computed<InboxQueue>(() => (isInboxQueue(route.query.f) ? route.query.f : 'open'))
const unreadOnly = ref(false)
const state = computed<InboxViewState>(() => ({
  queue: queue.value,
  tag: typeof route.query.tag === 'string' && route.query.tag ? route.query.tag : null,
  priority: parsePriorities(route.query.pr),
  unread: unreadOnly.value,
  team: typeof route.query.team === 'string' && route.query.team ? route.query.team : null,
  overdue: route.query.od === '1',
  number: typeof route.query.num === 'string' && route.query.num ? route.query.num : null,
}))
function setState(patch: Partial<InboxViewState>) {
  const next = { ...state.value, ...patch }
  unreadOnly.value = next.unread
  void router.replace({ query: { ...route.query, f: next.queue, tag: next.tag ?? undefined, pr: next.priority.join(',') || undefined, team: next.team ?? undefined, od: next.overdue ? '1' : undefined, num: next.number ?? undefined, c: 'queue' in patch ? undefined : route.query.c, p: 'queue' in patch ? undefined : route.query.p } })
}
const selected = computed(() => (typeof route.query.c === 'string' ? route.query.c : null))

// Search: what is typed narrows the loaded rows at once; once typing pauses (and it is 2 characters or more) the API
// searches names, phones and the last 180 days of messages.
const search = ref('')
const asked = ref<string | null>(null)
const term = computed(() => searchTerm(search.value))
function onSearch(value: string) {
  asked.value = searchTerm(value)?.q ?? null
}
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
  search.value = ''
  asked.value = null
})
const chat = useConversation(selected)

// Team names for assignment and "sent by" (needs workspace.members.view; agents fall back to "teammate").
const { data: members } = useAsyncData(
  () => `members:${session.workspaceId}`,
  async () => {
    try {
      return (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId], default: () => [] },
)
const nameOf = (id?: string | null) => (id ? (id === session.user?.id ? t('inbox.youName') : members.value.find((m) => m.user_id === id)?.name ?? null) : null)

const { count: mentionCount, refresh: refreshMentions } = useMentionCount()
const queues = computed(() => [
  { id: 'open', label: t('inbox.filters.open') },
  { id: 'mine', label: t('inbox.filters.mine'), count: session.workspace?.badges?.assigned_to_me ?? 0 },
  { id: 'unassigned', label: t('inbox.filters.unassigned') },
  { id: 'mentions', label: t('inbox.filters.mentions'), count: mentionCount.value },
  { id: 'snoozed', label: t('inbox.filters.snoozed') },
  { id: 'closed', label: t('inbox.filters.closed') },
])
const queueChip = computed({ get: () => queue.value as string, set: (v: string | string[] | undefined) => isInboxQueue(v) && v !== queue.value && setState({ queue: v }) })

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
const saved = useSavedViews()
const activeView = computed(() => saved.views.value.find((v) => sameFilters(v.filters ?? {}, filters.value))?.id ?? null)
function applyView(v: InboxView) {
  const { state: next, q } = stateFromFilters(v.filters)
  search.value = q
  asked.value = searchTerm(q)?.q ?? null
  setState(next)
}
const viewError = (e: unknown) => (e instanceof ApiError && (e.code === 'view-exists' || e.code === 'too-many-views') ? t(`inbox.views.errors.${e.code}`) : explain(e))
async function saveView(name: string) {
  try {
    await saved.create(name, filters.value)
    toast.success(t('inbox.views.savedDone', { name }))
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
])
function dropFilter(id: string) {
  setState(id === 'unread' ? { unread: false } : id === 'priority' ? { priority: [] } : id === 'team' ? { team: null } : id === 'overdue' ? { overdue: false } : id === 'number' ? { number: null } : { tag: null })
}
const clearFilters = () => setState({ unread: false, priority: [], tag: null, team: null, overdue: false, number: null })

// Mentions: the list opens from the bell here, from the rail and from the phone top bar (?mentions=1).
const mentionsOpen = computed({
  get: () => route.query.mentions === '1',
  set: (v: boolean) => void router.replace({ query: { ...route.query, mentions: v ? '1' : undefined } }),
})
function openMention(m: InboxMention) {
  void router.push({ query: { ...route.query, mentions: undefined, c: m.conversation_id, p: undefined } })
}
onMounted(refreshMentions)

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

async function send(text: string, key: string = crypto.randomUUID(), force = false) {
  try {
    await chat.send(text, key, force)
    void list.refresh()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'conversation-changed') {
      // not sent: the text goes back to the box, under the reply that got there first
      chat.discard(`local-${key}`)
      const newer = e.problem.message as Message | undefined
      collision.value = {
        text,
        by: nameOf(newer?.sent_by),
        preview: newer ? messageView(newer.type ?? 'text', newer.content as Record<string, unknown> | null).text : null,
      }
      void chat.refresh()
      return
    }
    if (e instanceof ApiError && e.code === 'window-closed') {
      // the text can't go out any more: drop it and offer a template
      chat.discard(`local-${key}`)
      justClosed.value = selected.value
      chat.markWindowClosed()
      return
    }
    toast.error(explain(e))
  }
}

async function sendTemplate(template: TemplatePayload, key: string) {
  await chat.sendTemplate(template, key)
  justClosed.value = null
  void list.refresh()
}
function sendAnyway(text: string) {
  collision.value = null
  if (text.trim()) void send(text, crypto.randomUUID(), true)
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
    const people = members.value.filter((m) => m.user_id && m.name).map((m) => ({ id: m.user_id as string, name: m.name as string }))
    await chat.editNote(note.id, body, mentionIds(body, people, note.mentions))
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
  } catch (e) {
    toast.error(explain(e))
  }
}
async function unsnooze() {
  try {
    await chat.unsnooze()
    toast.success(t('inbox.snooze.woken'))
    void list.refresh()
  } catch (e) {
    toast.error(explain(e))
  }
}

// Bulk actions: tick rows (the "Select" button or X; Shift+click ticks the rows in between), then one request.
const selecting = ref(false)
const picked = ref<string[]>([])
let anchor: string | null = null
function toggleRow(id: string, shift: boolean) {
  const ids = shown.value.map((c) => c.id as string)
  if (shift && anchor && picked.value.includes(anchor)) picked.value = [...new Set([...picked.value, ...selectRange(ids, anchor, id)])].slice(0, BULK_MAX)
  else picked.value = picked.value.includes(id) ? picked.value.filter((x) => x !== id) : [...picked.value, id].slice(0, BULK_MAX)
  anchor = id
}
function stopSelecting() {
  selecting.value = false
  picked.value = []
  anchor = null
}
watch(filters, () => (picked.value = []))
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
  if (m.local) void send(m.local.text, m.local.key, m.local.force === true)
}

async function assign(userId: string | null) {
  try {
    await chat.update({ assignee_id: userId })
    toast.success(userId ? t('inbox.assignedTo', { name: nameOf(userId) ?? t('inbox.teammate') }) : t('inbox.unassignedDone'))
    void session.load()
  } catch (e) {
    toast.error(explain(e))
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

// "Create order" for this customer (#112): the sheet, from the chat header, the customer panel or N.
const creating = ref(false)
const canCreateOrder = computed(() => can('orders.orders.create') && !chat.ordersHidden.value && !!chat.conversation.value)
function openCreate() {
  if (!canCreateOrder.value) return false
  creating.value = true
}

// Leaving a view that was opened from the one before it (list → chat → customer) steps back in history, so the
// browser's Back button is not left with a second copy of the same view; a view opened from a link is replaced.
function leave(query: Record<string, string | undefined>) {
  const to = { query: { ...route.query, ...query } }
  if (leaveByGoingBack(window.history.state?.back, router.resolve(to).fullPath)) router.back()
  else void router.replace(to)
}
// Keyboard: Esc closes the chat on narrow screens (the list comes back).
function close() {
  leave({ c: undefined, p: undefined })
}

// Narrow screens show one thing at a time: the list, then the chat (?c=), then the customer and their orders
// (?p=customer). From `md` the list stays beside the chat; from `2xl` the customer panel does too (below that it
// takes the chat's place, so the chat is never squeezed between two columns).
const md = useBreakpoint('md')
const view = computed<'list' | 'chat' | 'customer'>(() => (!selected.value ? 'list' : route.query.p === 'customer' ? 'customer' : 'chat'))
function openCustomer() {
  router.push({ query: { ...route.query, p: 'customer' } })
}
function closeCustomer() {
  leave({ p: undefined })
}
watch(view, (v, was) => v === 'chat' && was === 'customer' && nextTick(() => chatView.value?.toBottom()))

// Where one view replaces another (phones; the customer panel below `2xl`), the keyboard and screen readers follow:
// focus goes to the new view's back button, or back in the list to the conversation that was open.
const root = ref<HTMLElement | null>(null)
const xxl = useBreakpoint('2xl')
const lastOpen = ref<string | null>(null)
watch(selected, (_, was) => (lastOpen.value = was ?? lastOpen.value))
function focusView(v: 'list' | 'chat' | 'customer') {
  const el = v === 'list'
    ? (lastOpen.value && root.value?.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(lastOpen.value)}"]`)) || root.value?.querySelector<HTMLElement>('[data-view-focus="list"]')
    : root.value?.querySelector<HTMLElement>(`[data-view-focus="${v}"]`)
  el?.focus()
}
const replaces = (v: string, was: string) => (!md.value && v !== was) || (!xxl.value && (v === 'customer' || was === 'customer'))
watch(view, (v, was) => replaces(v, was) && nextTick(() => focusView(v)))
// The chat arrives after its outline: the outline's back button had focus and is gone.
watch(() => chat.conversation.value?.id, (id) => id && !md.value && nextTick(() => (document.activeElement === document.body || !document.activeElement) && focusView(view.value)))

// Keyboard: J / K move through the conversations (Enter opens the focused one), R goes to the reply box, / to the
// search box. Listed in the shortcuts sheet (`?`).
const chatView = ref<{ toBottom: () => void; focusComposer: () => void; focusNote: () => unknown; openTool: (tool: 'snooze' | 'priority' | 'tags') => unknown } | null>(null)
function moveConversation(delta: 1 | -1) {
  const links = [...(root.value?.querySelectorAll<HTMLElement>('[data-conversation]') ?? [])]
  const active = document.activeElement as HTMLElement | null
  let at = links.findIndex((l) => l === active)
  if (at === -1) at = links.findIndex((l) => l.dataset.conversation === selected.value)
  const to = links[moveIndex(at, links.length, delta)]
  if (!to) return false
  to.focus()
  to.scrollIntoView({ block: 'nearest' })
}
useShortcuts({
  j: () => moveConversation(1),
  k: () => moveConversation(-1),
  r: () => (chatView.value && view.value !== 'customer' ? chatView.value.focusComposer() : false),
  n: () => openCreate(),
  // the open conversation: M a note for the team, E close it, S snooze, T tags, P priority
  m: () => (chatView.value && view.value !== 'customer' ? chatView.value.focusNote() : false),
  e: () => (chatView.value && can('inbox.conversations.reply') && chat.conversation.value?.status === 'open' ? void setStatus('closed') : false),
  s: () => (chatView.value && view.value !== 'customer' ? chatView.value.openTool('snooze') : false),
  t: () => (chatView.value && view.value !== 'customer' ? chatView.value.openTool('tags') : false),
  p: () => (chatView.value && view.value !== 'customer' ? chatView.value.openTool('priority') : false),
  // X ticks the focused conversation (as on the board)
  x: () => {
    if (!can('inbox.conversations.reply')) return false
    const id = (document.activeElement as HTMLElement | null)?.dataset?.conversation ?? selected.value
    if (!id || !shown.value.some((c) => c.id === id)) return false
    selecting.value = true
    toggleRow(id, false)
  },
  '/': () => {
    const box = root.value?.querySelector<HTMLElement>('[data-inbox-search] input')
    if (!box || !box.offsetParent) return false
    box.focus()
  },
})

// One h1 per view: the list's title, or on a phone whatever fills the screen.
const listTag = computed(() => (md.value || view.value === 'list' ? 'h1' : 'h2'))
</script>

<template>
  <div ref="root" class="flex min-h-0 flex-1">
    <!-- Conversations -->
    <section
      class="flex w-full shrink-0 flex-col border-e border-line bg-surface md:w-[340px]"
      :class="selected ? 'max-md:hidden' : ''"
      :aria-label="t('inbox.conversations')"
    >
      <header class="border-b border-line px-4 py-3">
        <div class="flex min-h-10 items-center justify-between gap-2">
          <component :is="listTag" tabindex="-1" data-view-focus="list" class="font-display text-h2 font-bold tracking-[-0.02em] outline-none">{{ t('nav.inbox') }}</component>
          <div class="flex items-center gap-1">
            <UiButton variant="secondary" size="sm" aria-haspopup="dialog" data-inbox-filters @click="filtersOpen = true">
              <UiIcon name="filter" :size="16" /><span class="max-[360px]:sr-only">{{ t('shell.filters.button') }}</span>
              <template v-if="narrowingCount(state)">
                <UiBadge tone="indigo" :count="narrowingCount(state)" aria-hidden="true" />
                <span class="sr-only">{{ t('shell.filters.on', { n: formatNumber(narrowingCount(state), locale) }) }}</span>
              </template>
            </UiButton>
            <UiButton variant="ghost" size="sm" class="relative" data-mentions aria-haspopup="dialog" :aria-label="mentionCount ? t('inbox.mentions.buttonUnread', { n: formatNumber(mentionCount, locale) }) : t('inbox.mentions.title')" @click="mentionsOpen = true">
              <UiIcon name="bell" :size="18" /><UiBadge v-if="mentionCount" tone="indigo" :count="mentionCount" aria-hidden="true" />
            </UiButton>
            <UiButton v-if="can('inbox.conversations.reply')" variant="ghost" size="sm" data-select-toggle :aria-pressed="selecting" @click="selecting ? stopSelecting() : (selecting = true)">
              <UiIcon name="checkCircle" :size="16" />{{ t('inbox.bulk.select') }}
            </UiButton>
          </div>
        </div>
        <!-- From `md` the list is a 340 px column: the queues wrap so "Closed" is never scrolled out of sight -->
        <UiFilterChips v-model="queueChip" class="mt-2" :wrap="md" :label="t('inbox.queue')" :chips="queues" />
        <UiSearchField v-model="search" data-inbox-search class="mt-3" :debounce="350" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" :hint="searchHint" @search="onSearch" />
        <UiFilterChips v-if="applied.length" class="mt-2" removable clearable wrap :label="t('inbox.views.applied')" :chips="applied" @remove="dropFilter" @clear="clearFilters" />
      </header>
      <InboxBulkBar
        v-if="selecting"
        :count="picked.length"
        :loaded="shown.length"
        :queue="queue"
        :members="members"
        :can-assign-others="can('inbox.conversations.assign')"
        :tags="tags"
        :teams="teams"
        :can-manage-tags="can('inbox.tags.manage')"
        :time-zone="timeZone"
        :busy="busyBulk"
        @act="runBulk"
        @all="picked = shown.slice(0, BULK_MAX).map((c) => c.id as string)"
        @clear="stopSelecting"
        @tags-created="reloadTags"
      />

      <div class="flex-1 overflow-y-auto">
        <div v-if="list.loading.value && !list.items.value.length" aria-busy="true">
          <div v-for="i in 7" :key="i" class="flex gap-3 border-b border-line px-4 py-3.5">
            <UiSkeleton class="size-10 shrink-0 !rounded-chip" />
            <div class="flex-1 space-y-2 pt-0.5"><div class="flex justify-between gap-6"><UiSkeleton class="h-4 w-1/2" /><UiSkeleton class="h-3 w-10" /></div><UiSkeleton class="h-3 w-3/4" /></div>
          </div>
        </div>
        <UiErrorState v-else-if="list.error.value" compact :message="explain(list.error.value)" :request-id="list.error.value.problem.requestId" :retrying="list.loading.value" @retry="list.reload()" />
        <template v-else-if="!list.items.value.length">
          <UiEmptyState v-if="searched" compact variant="filtered" :title="t('inbox.search.none')" :body="t('inbox.search.noneApi')">
            <UiButton variant="secondary" size="sm" @click="search = ''; asked = null">{{ t('inbox.search.clear') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="narrowingCount(state)" variant="filtered" :title="t('inbox.views.emptyFiltered.title')" :body="t('inbox.views.emptyFiltered.body')">
            <UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState
            v-else-if="queue === 'open'"
            variant="first-run"
            icon="inbox"
            :title="t('inbox.empty.open.title')"
            :body="t('inbox.empty.open.body')"
            :steps="[t('inbox.empty.open.step1'), t('inbox.empty.open.step2')]"
            :learn-more-href="helpUrl('inbox', locale)"
            :learn-more-label="t('inbox.empty.open.guide')"
          >
            <SetupHint :needs="['whatsapp']" />
          </UiEmptyState>
          <UiEmptyState v-else :variant="queue === 'closed' || queue === 'snoozed' || queue === 'mentions' ? 'default' : 'done'" :icon="queue === 'mentions' ? 'bell' : queue === 'snoozed' ? 'clock' : undefined" :title="t(`inbox.empty.${queue}.title`)" :body="t(`inbox.empty.${queue}.body`)" />
        </template>
        <UiEmptyState v-else-if="!shown.length" compact variant="filtered" :title="t('inbox.search.none')" :body="t(list.hasMore.value ? 'inbox.search.noneMore' : 'inbox.search.noneAll')">
          <UiButton variant="secondary" size="sm" @click="search = ''; asked = null">{{ t('inbox.search.clear') }}</UiButton>
        </UiEmptyState>
        <ul v-else>
          <li v-for="c in shown" :key="c.id">
            <ConversationItem
              :conversation="c"
              :active="c.id === selected"
              :assignee-name="nameOf(c.assignee_id)"
              :team-name="teamNameOf(c.team_id)"
              :number="manyNumbers ? numberById(c.number_id) : null"
              :highlight="search.trim() ? (term?.q ?? search.trim()) : null"
              :selecting="selecting"
              :selected="picked.includes(c.id as string)"
              :time-zone="timeZone"
              @toggle="toggleRow(c.id as string, $event)"
            />
          </li>
        </ul>
        <div v-if="list.items.value.length" class="px-4 py-3">
          <UiPagination :loaded="list.items.value.length" :has-more="list.hasMore.value" :loading="list.loading.value" @load-more="list.loadMore()" />
        </div>
      </div>
    </section>

    <!-- Chat -->
    <template v-if="selected">
      <!-- Loading: a chat's outline (header, a few bubbles, the reply box) -->
      <div v-if="chat.loading.value && !chat.conversation.value" class="flex min-w-0 flex-1 flex-col" aria-busy="true">
        <div class="flex items-center gap-3 border-b border-line bg-surface px-3 py-3 md:px-5">
          <UiButton class="md:hidden" data-view-focus="chat" icon="arrowStart" :label="t('inbox.backToList')" variant="ghost" size="sm" @click="close" />
          <component :is="md ? 'h2' : 'h1'" class="sr-only">{{ t('inbox.loadingChat') }}</component>
          <UiSkeleton class="size-10 !rounded-chip" /><div class="space-y-2"><UiSkeleton class="h-4 w-32" /><UiSkeleton class="h-3 w-24" /></div>
        </div>
        <div class="flex-1 space-y-3 px-3 py-4 md:px-5">
          <UiSkeleton class="h-12 w-3/5 !rounded-card" /><UiSkeleton class="ms-auto h-10 w-2/5 !rounded-card" /><UiSkeleton class="h-16 w-1/2 !rounded-card" /><UiSkeleton class="ms-auto h-10 w-1/3 !rounded-card" />
        </div>
        <div class="border-t border-line bg-surface px-3 py-3 md:px-5"><UiSkeleton class="h-20 w-full !rounded-card" /></div>
      </div>
      <div v-else-if="chat.error.value" class="flex min-w-0 flex-1 items-center justify-center">
        <UiErrorState :message="explain(chat.error.value)" :request-id="chat.error.value.problem.requestId" no-retry>
          <UiButton variant="secondary" @click="close"><UiIcon name="arrowStart" :size="16" />{{ t('inbox.backToList') }}</UiButton>
        </UiErrorState>
      </div>
      <template v-else-if="chat.conversation.value && permsLoaded">
        <ChatView
          ref="chatView"
          :class="view === 'customer' ? 'max-2xl:hidden' : ''"
          :heading-tag="!md && view === 'chat' ? 'h1' : 'h2'"
          :conversation="chat.conversation.value"
          :messages="chat.messages.value"
          :notes="chat.notes.value"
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
          @keydown.esc="close"
          @back="close"
          @customer="openCustomer"
          @send="send"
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
        <CustomerPanel
          :class="view === 'customer' ? 'max-2xl:min-w-0 max-2xl:flex-1' : 'max-2xl:hidden'"
          :heading-tag="!md && view === 'customer' ? 'h1' : 'h2'"
          :conversation="chat.conversation.value"
          :orders="chat.orders.value"
          :orders-hidden="chat.ordersHidden.value"
          :can-confirm="can('orders.orders.confirm')"
          :can-update="can('orders.orders.update')"
          :can-create-order="canCreateOrder"
          :busy-order="busyOrder"
          :teams="teams"
          :can-move-team="can('inbox.conversations.reply') && (can('inbox.conversations.assign') || !chat.conversation.value.assignee_id || chat.conversation.value.assignee_id === session.user?.id)"
          :name-of="nameOf"
          @team="moveTeam"
          @back="closeCustomer"
          @order-action="orderAction"
          @create-order="openCreate"
        />
        <ChatOrderSheet v-model="creating" :conversation="chat.conversation.value" @created="chat.addOrder($event)" />
      </template>
    </template>
    <section v-else class="flex-1 items-center justify-center max-md:hidden md:flex">
      <UiEmptyState icon="inbox" :title="t('inbox.pick.title')" :body="t('inbox.pick.body')" />
    </section>

    <InboxFiltersSheet
      v-model="filtersOpen"
      :state="state"
      :tags="tags"
      :teams="teams"
      :numbers="manyNumbers ? waNumbers : []"
      :views="saved.views.value"
      :active-view="activeView"
      :save-view="saveView"
      :rename-view="renameView"
      @change="setState"
      @apply="applyView"
      @remove="removeView"
      @clear="clearFilters"
    />
    <MentionsSheet v-model="mentionsOpen" :name-of="nameOf" @open="openMention" />

    <UiModal v-model="cancelOpen" :title="t('order.cancelTitle', { n: orderNo(cancelling?.number) })" size="sm">
      <p class="text-body leading-relaxed text-muted">{{ t('order.cancelBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="cancelling = null">{{ t('order.keep') }}</UiButton>
        <UiButton variant="danger" @click="cancelling && orderAction(cancelling, 'cancel')">{{ t('order.cancelYes') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
