import { ORDER_FILTERS, ORDER_GROUPS, allowedOrder } from '../utils/orders'
import {
  INBOX_CHANNELS, OWNED_QUEUES, PRIORITIES, VALUES_MAX, VIEW_FIELDS, fieldPatch, narrowingCount, queuePatch, sameView, stateFromView, tagDot, viewFilters, viewFromQuery, viewQuery, wholeQueue,
  type InboxChannel, type InboxQueue, type InboxViewState, type ViewField,
} from '../utils/tools'
import { useInboxCounts } from './useInboxCounts'
import { useInboxPeople } from './useInboxPeople'
import { useInboxSearch } from './useInboxSearch'
import { useInboxTags } from './useInboxTools'

type Also = 'unread' | 'overdue'

/**
 * The inbox's view (its queue and what narrows it) and its filters as the kit draws them, one source for the side panel,
 * the phone's sheet and the chips above the list. The view lives in the address: every change goes there, beside the
 * open chat.
 *
 * The numbers (GET /inbox/counts) follow the filters: each says how many conversations its group would leave with it, under all the
 * other filters. The API counts them exactly; the screen writes 999+ from 1,000, and 120+ where the API only knows "at least".
 */
export function useInboxFilters() {
  const { t } = useI18n()
  const route = useRoute()
  const router = useRouter()
  const session = useSessionStore()
  const { can, loaded: permsLoaded } = usePermissions()
  const { enabled, optIn, loaded: featuresLoaded } = useFeatures()
  const { members } = useInboxPeople()
  const { teams } = useTeams()
  const { tags } = useInboxTags()
  const { active: numbers, byId: numberById } = useWhatsAppNumbers()
  const { counts, facets: c, size, follow } = useInboxCounts()
  const asked = useInboxSearch()

  const onInbox = computed(() => route.path === '/inbox')
  const seesOrders = computed(() => can('orders.orders.view') && enabled('orders'))
  const mayOrder = computed(() => ({ orders: seesOrders.value, risk: enabled('risk') }))
  const state = computed<InboxViewState>(() => {
    const s = onInbox.value ? viewFromQuery(route.query) : wholeQueue()
    // an order filter this person may not use is left out (the API would refuse the whole list) once that is known
    return s.order.length && permsLoaded.value && featuresLoaded.value ? { ...s, order: s.order.filter((o) => allowedOrder(o, mayOrder.value)) } : s
  })
  /** The address of the view with a change: the same queue keeps the open chat open. */
  function address(patch: Partial<InboxViewState>) {
    const next = { ...state.value, ...patch }
    const keep = onInbox.value && next.queue === state.value.queue ? { c: route.query.c, p: route.query.p, v: route.query.v } : {}
    return { path: '/inbox', query: { ...viewQuery(next), ...keep } }
  }
  const set = (patch: Partial<InboxViewState>) => void router[onInbox.value ? 'replace' : 'push'](address(patch))
  const clear = () => set(wholeQueue(state.value.queue))

  const numberName = (id: string) => {
    const n = numberById(id)
    const name = n?.label?.trim() || n?.display_phone_number || n?.external_id || t('inbox.number.one')
    return n?.test ? `${name} (${t('whatsapp.list.test')})` : name
  }
  /** The words of a value the lists here don't have: a deleted tag or team, someone who left, a channel turned off since. */
  function nameOf(field: string, value: string): string {
    switch (field as ViewField) {
      case 'order': return t(`inbox.byOrder.${value}`)
      case 'channel': return isChannel(value) ? t(`inbox.channel.${value}`) : numberName(value)
      case 'team': return t('inbox.team.one')
      case 'tag': return t('inbox.tags.one')
      // a view saved elsewhere may hold these beside people
      case 'assignee': return value === 'me' ? t('inbox.filters.mine') : value === 'unassigned' ? t('inbox.filters.unassigned') : t('inbox.teammate')
      default: return value
    }
  }

  const narrowed = computed(() => narrowingCount(state.value))

  // Saved views: the one the list shows now, if any, stands in for its queue (as its own row, or tab).
  const saved = useListViews('inbox')
  const filters = computed(() => viewFilters(state.value, onInbox.value ? asked.value : null))
  watch(filters, follow, { immediate: true })
  const opened = computed(() => (typeof route.query.v === 'string' ? saved.views.value.find((v) => v.id === route.query.v) ?? null : null))
  const activeView = computed(() => (onInbox.value ? viewOnScreen(saved.views.value.filter((v) => v.usable), (v) => sameView(v, filters.value), opened.value?.id) : null))
  const inView = computed(() => !!activeView.value && (!!narrowed.value || !!asked.value))
  const viewAddress = (v: ListView) => ({ path: '/inbox', query: { ...viewQuery(stateFromView(v).state), v: v.id } })
  /** Another queue keeps the filters. From a saved view it is the queue as it is: the filters were the view's. */
  const queueAddress = (queue: InboxQueue) => (inView.value ? { path: '/inbox', query: viewQuery(wholeQueue(queue)) } : address(queuePatch(queue)))

  /** The number beside a counted value: none until they are here. */
  const shown = (n: number | null | undefined) => (n === null || n === undefined ? null : capped(n, c.value?.partial))
  /** 0 when the answer leaves the value out. */
  const nOf = <T extends { count: number }>(list: T[] | undefined, is: (x: T) => boolean) => shown(list ? list.find(is)?.count ?? 0 : null)

  const all = computed<FilterField[]>(() => {
    const field = (id: ViewField, title: string, options: FilterOption[], hint?: string): FilterField => ({ id, title, many: true, max: VALUES_MAX, options, hint })
    const channels: InboxChannel[] = INBOX_CHANNELS.filter((x) => x === 'whatsapp' || optIn(x as 'instagram' | 'messenger' | 'webchat'))
    const orders = seesOrders.value ? [...ORDER_GROUPS, ...ORDER_FILTERS.filter((o) => o === 'any' || o === 'none')].filter((o) => o !== 'high_risk' || enabled('risk')) : []
    // a number is a part of WhatsApp: one group to a person, and to the API
    const own = numbers.value.length > 1 ? numbers.value.map((n) => ({ value: n.id ?? '', label: numberName(n.id ?? ''), count: nOf(c.value?.numbers, (x) => x.number_id === n.id), sub: channels.length > 1 })) : []
    const places = channels.length > 1 ? channels.flatMap((x) => [{ value: x as string, label: t(`inbox.channel.${x}`), count: shown(c.value?.channels[x]) }, ...(x === 'whatsapp' ? own : [])]) : own
    const people = members.value.filter((m) => m.user_id && m.name)
    return [
      field('order', t('inbox.byOrder.label'), orders.map((o) => ({ value: o, label: t(`inbox.byOrder.${o}`), count: o === 'none' ? null : shown(c.value?.orders?.[o]), tone: o === 'high_risk' ? 'danger' as const : undefined }))),
      { ...field('channel', t(channels.length < 2 ? 'inbox.number.label' : own.length ? 'inbox.narrow.channelNumbers' : 'inbox.narrow.channel'), places), limit: 10 },
      field(
        'assignee', t('inbox.narrow.assignee'),
        people.length > 1 ? people.map((m) => ({ value: m.user_id as string, label: m.user_id === session.user?.id ? t('inbox.side.you', { name: m.name }) : (m.name as string), count: nOf(c.value?.teammates, (x) => x.user_id === m.user_id) })) : [],
        OWNED_QUEUES.includes(state.value.queue) ? t('inbox.narrow.ownedHint', { queue: t(`inbox.filters.${state.value.queue}`) }) : undefined,
      ),
      field('team', t('inbox.team.label'), teams.value.length ? [...teams.value.map((x) => ({ value: x.id, label: x.name })), { value: 'none', label: t('inbox.team.none') }] : []),
      field('tag', t('inbox.tags.label'), tags.value.map((x) => ({ value: x.id, label: x.name, dot: tagDot(x.color) }))),
      field('priority', t('inbox.priority.label'), PRIORITIES.map((p) => ({ value: p, label: t(`inbox.priority.${p}`) }))),
      { id: 'also', title: t('inbox.narrow.also'), many: true, options: [{ value: 'unread', label: t('inbox.unreadOnly') }, { value: 'overdue', label: t('inbox.due.filter') }], hint: t('inbox.due.filterHint') },
    ]
  })
  const fields = computed(() => all.value.filter((f) => f.options.length))
  const sortField = computed<FilterField>(() => ({ id: 'sort', title: t('inbox.sort.label'), many: false, required: true, options: (['newest', 'oldest_waiting'] as const).map((s) => ({ value: s, label: t(`inbox.sort.${s}`) })), hint: t('inbox.sort.hint') }))
  const chosen = computed(() => chosenOf(state.value))
  /** What is on, a chip for each value. */
  const chipsOf = (s: InboxViewState) => appliedFilters([...all.value, sortField.value], chosenOf(s), nameOf)
  const applied = computed(() => chipsOf(state.value))
  /** A view in words: its queue, what narrows it, its search. */
  const wordsOf = (s: InboxViewState, q: string | null) => [t('inbox.views.queue', { name: t(`inbox.filters.${s.queue}`) }), ...chipsOf(s).map((a) => a.label), ...(q ? [`"${q}"`] : [])]
  const describe = (v: ListView) => { const { state: s, q } = stateFromView(v); return wordsOf(s, q) }
  /** What a view saved now would keep. */
  const keeps = computed(() => wordsOf(state.value, asked.value))
  /** A phone's daily shortcuts: what waits for an answer, and the orders that lose money first. */
  const quick = computed(() => shortcuts(fields.value, chosen.value, [['also', 'unread'], ['also', 'overdue'], ['order', 'awaiting_confirmation'], ['order', 'high_risk'], ['order', 'awaiting_deposit']]))

  /** What a press on a value changes: on, off, or in the place of another. */
  function patchOf(field: string, value: string): Partial<InboxViewState> {
    if (field === 'also') return { [value]: !state.value[value as Also] }
    if (field === 'sort') return { sort: value === 'oldest_waiting' ? value : null }
    return fieldPatch(state.value, (field === 'channel' && !isChannel(value) ? 'number' : field) as ViewField, value)
  }
  const press = (field: string, value: string) => set(patchOf(field, value))
  const pressId = (id: string) => press(filterOf(id).field, filterOf(id).value)
  /** The view without one of the filters that are on, by its chip's id. */
  const without = (id: string): InboxViewState => ({ ...state.value, ...(filterOf(id).field === 'sort' ? { sort: null } : patchOf(filterOf(id).field, filterOf(id).value)) })
  const remove = (id: string) => set(without(id))

  return { state, filters, set, clear, press, pressId, remove, without, fields, sortField, chosen, applied, quick, counts, size, saved, opened, activeView, inView, viewAddress, queueAddress, describe, keeps }
}

const isChannel = (v: string): v is InboxChannel => (INBOX_CHANNELS as readonly string[]).includes(v)
/** What is chosen in each field as the screen has them: the channels and the numbers in one. */
const chosenOf = (s: InboxViewState): Chosen => ({
  ...Object.fromEntries(VIEW_FIELDS.map((f) => [f, s[f]])),
  channel: [...s.channel, ...s.number],
  also: (['unread', 'overdue'] as Also[]).filter((k) => s[k]),
  sort: s.sort ? [s.sort] : [],
})
