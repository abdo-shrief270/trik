import { ORDER_FILTERS, ORDER_GROUPS, allowedOrder } from '../utils/orders'
import {
  INBOX_CHANNELS, LIST_FIELDS, OWNED_QUEUES, PRIORITIES, VIEW_FIELDS, fieldPatch, narrowingCount, queuePatch, sameView, stateFromView, tagDot, viewFilters, viewFromQuery, viewQuery, wholeQueue,
  type InboxChannel, type InboxQueue, type InboxViewState, type ViewField,
} from '../utils/tools'
import { useInboxCounts } from './useInboxCounts'
import { useInboxPeople } from './useInboxPeople'
import { useInboxSearch } from './useInboxSearch'
import { useInboxTags, useSavedViews, type InboxView } from './useInboxTools'

type Also = 'unread' | 'overdue'

/**
 * The inbox's view (its queue and what narrows it) and its filters as the kit draws them, one source for the side panel,
 * the phone's sheet and the chips above the list. The view lives in the address: every change goes there, beside the
 * open chat.
 *
 * The numbers (GET /inbox/counts) are of the whole open queue. They show only while that is what the list shows: with
 * a filter, a search or another queue they would promise rows that are not there.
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
  const { counts } = useInboxCounts()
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
      case 'channel': return t(`inbox.channel.${value}`)
      case 'number': return numberName(value)
      case 'team': return t('inbox.team.one')
      case 'tag': return t('inbox.tags.one')
      default: return t('inbox.teammate')
    }
  }

  const narrowed = computed(() => narrowingCount(state.value))

  // Saved views: the one the list shows now, if any, stands in for its queue (as its own row, or tab).
  const saved = useSavedViews()
  const activeView = computed(() => (onInbox.value ? saved.views.value.find((v) => sameView(v, viewFilters(state.value, asked.value)))?.id ?? null : null))
  const inView = computed(() => !!activeView.value && (!!narrowed.value || !!asked.value))
  const viewAddress = (v: InboxView) => ({ path: '/inbox', query: { ...viewQuery(stateFromView(v).state), v: v.id } })
  /** Another queue keeps the filters. From a saved view it is the queue as it is: the filters were the view's. */
  const queueAddress = (queue: InboxQueue) => (inView.value ? { path: '/inbox', query: viewQuery(wholeQueue(queue)) } : address(queuePatch(queue)))

  const c = computed(() => (state.value.queue === 'open' && !narrowed.value && !asked.value ? counts.value : null))
  /** The number beside a counted value: 0 when the answer leaves it out, none while the numbers are hidden. */
  const nOf = <T extends { count: number }>(list: T[] | undefined, is: (x: T) => boolean) => (list ? list.find(is)?.count ?? 0 : null)

  const all = computed<FilterField[]>(() => {
    const field = (id: ViewField, title: string, options: FilterOption[], hint?: string): FilterField => ({ id, title, many: LIST_FIELDS.includes(id), options, hint })
    const channels: InboxChannel[] = INBOX_CHANNELS.filter((x) => x === 'whatsapp' || optIn(x as 'instagram' | 'messenger' | 'webchat'))
    const orders = seesOrders.value ? [...ORDER_GROUPS, ...ORDER_FILTERS.filter((o) => o === 'any' || o === 'none')].filter((o) => o !== 'high_risk' || enabled('risk')) : []
    const people = members.value.filter((m) => m.user_id && m.name)
    return [
      field('order', t('inbox.byOrder.label'), orders.map((o) => ({ value: o, label: t(`inbox.byOrder.${o}`), count: o === 'none' ? null : c.value?.orders?.[o] ?? null, tone: o === 'high_risk' ? 'danger' as const : undefined }))),
      field('channel', t('inbox.narrow.channel'), channels.length > 1 ? channels.map((x) => ({ value: x, label: t(`inbox.channel.${x}`), count: c.value?.channels[x] ?? null })) : []),
      field('number', t('inbox.number.label'), numbers.value.length > 1 ? numbers.value.map((n) => ({ value: n.id ?? '', label: numberName(n.id ?? ''), count: nOf(c.value?.numbers, (x) => x.number_id === n.id) })) : []),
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
  const chosen = computed<Chosen>(() => ({
    ...Object.fromEntries(VIEW_FIELDS.map((f) => [f, state.value[f]])),
    also: (['unread', 'overdue'] as Also[]).filter((k) => state.value[k]),
    sort: state.value.sort ? [state.value.sort] : [],
  }))
  /** What is on, a chip for each value. */
  const applied = computed(() => appliedFilters([...all.value, sortField.value], chosen.value, nameOf))
  /** A phone's daily shortcuts: what waits for an answer, and the orders that lose money first. */
  const quick = computed(() => shortcuts(fields.value, chosen.value, [['also', 'unread'], ['also', 'overdue'], ['order', 'awaiting_confirmation'], ['order', 'high_risk'], ['order', 'awaiting_deposit']]))

  /** A value was pressed: on, off, or in the place of another. */
  function press(field: string, value: string) {
    if (field === 'also') set({ [value]: !state.value[value as Also] })
    else if (field === 'sort') set({ sort: value === 'oldest_waiting' ? value : null })
    else set(fieldPatch(state.value, field as ViewField, value))
  }
  const pressId = (id: string) => press(filterOf(id).field, filterOf(id).value)
  const remove = (id: string) => (filterOf(id).field === 'sort' ? press('sort', 'newest') : pressId(id))

  return { state, set, clear, press, pressId, remove, fields, sortField, chosen, applied, quick, counts, saved, activeView, inView, viewAddress, queueAddress }
}
