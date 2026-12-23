import type { InboxMention } from './useInboxTools'
import {
  afterReading, appendPage, applyRead, availableTabs, fromMention, isMentionRow, mentionIdOf, mergeFresh, noteIdOf, tabCounts, withExcerpts,
  type ApiNotification, type NotificationUnread, type NotifyKind, type NotifyTab,
} from '../utils/notifications'

/**
 * Notifications (W64, X5): what a person was told about in this workspace.
 *
 * Two sources, one list:
 * - `GET /notifications` (the `notifications` feature; no permission: always the caller's own), by kind, in cursor
 *   pages; unread counts by kind from `/notifications/unread-count`.
 * - `GET /inbox/mentions`, today's bell. A notification keeps ids only, so it has no text of the note: the Mentions
 *   tab reads the mentions feed wherever the person may open the inbox (it has the excerpt), and a "mentioned" row
 *   under "All" borrows the excerpt of the same note. Where notifications are not turned on, the mentions feed is
 *   the whole panel, exactly what the mentions sheet showed.
 *
 * Marking read is optimistic and rolled back when the request fails; a mention and its notification are read
 * together. New rows arrive by a live hint or the poll: they are added at the top at once, or held back (`incoming`)
 * while the pointer or the keyboard is in the list, so nothing moves under a click.
 */

const ws = () => useSessionStore().workspaceId
const asApiError = (e: unknown) => (e instanceof ApiError ? e : new ApiError(toProblem(0, null)))
/** The live messages that mean "your notifications changed". Read as plain strings: the last two are not in the app's typed list yet. */
const HINTS = new Set(['resync', 'mention.created', 'notification.created', 'notification.read'])
/** With live updates flowing the poll is only a safety net; without them it is the way news arrives. */
const POLL_LIVE_MS = 120_000
const POLL_MS = 30_000

/** What of the panel this person gets in this workspace. */
function useNotifyAccess() {
  const { can, loaded } = usePermissions()
  const { enabled, optIn, pending } = useFeatures()
  const session = useSessionStore()
  /** Permissions and features have answered: only then is "nothing for you here" true. */
  const ready = computed(() => loaded.value && !pending.value)
  /** The notifications feature is on (off in production until HQ turns it on). */
  const notificationsOn = computed(() => optIn('notifications') && !session.suspended)
  /** The older mentions feed: for someone who may open the inbox. */
  const mentionsOn = computed(() => loaded.value && can('inbox.conversations.view') && enabled('inbox') && !session.suspended)
  return { notificationsOn, mentionsOn, ready, can, enabled }
}

/** The one panel beside the rail (the layout mounts it): the bell, and an older "mentions" link, open it. */
export function useNotificationsPanel() {
  const open = useState('notify-panel', () => false)
  const kind = useState<NotifyKind | undefined>('notify-panel-kind', () => undefined)
  return {
    open, kind,
    show(which?: NotifyKind) {
      kind.value = which
      open.value = true
    },
  }
}

let counting: Promise<void> | null = null
let countingFor: string | null = null

/**
 * Unread counts, one state for the bell, the tabs and the phone page.
 *
 *   const { total, counts, refresh } = useNotificationCount()
 *   <UiRailItem icon="bell" :badge="total" … />
 */
export function useNotificationCount() {
  const unread = useState<NotificationUnread | null>('notify-unread', () => null)
  const owner = useState<string | null>('notify-unread-ws', () => null)
  const { count: mentions, refresh: refreshMentions } = useMentionCount()
  const { notificationsOn, mentionsOn } = useNotifyAccess()

  /** Asks the server. One request at a time, however many callers; a failure keeps the last numbers. */
  function refresh(): Promise<void> {
    const workspace = ws()
    // another workspace's request is not this one's answer
    if (counting && countingFor === workspace) return counting
    countingFor = workspace
    const mine: Promise<void> = (async () => {
      try {
        if (!workspace) return
        await Promise.all([
          notificationsOn.value
            ? call(useApi().GET('/notifications/unread-count', { params: inWorkspace() }))
              .then((res) => { if (ws() === workspace) { unread.value = res.data; owner.value = workspace } })
              .catch(() => {})
            : Promise.resolve().then(() => { unread.value = null }),
          mentionsOn.value ? refreshMentions() : Promise.resolve(),
        ])
      } finally {
        if (countingFor === workspace) counting = null
      }
    })()
    counting = mine
    return mine
  }

  // another workspace's numbers are never shown
  const mine = computed(() => (owner.value === ws() && notificationsOn.value ? unread.value : null))
  const counts = computed(() => tabCounts(mine.value, mentionsOn.value ? mentions.value : null))
  return { unread, owner, mentions, counts, total: computed(() => counts.value.all), notificationsOn, mentionsOn, refresh }
}

/**
 * Keeps the counts fresh while the calling component lives: on a live hint, and on a slow poll while the tab is
 * visible. `changed` runs after each refresh that was asked for by a hint, and after a poll that found different
 * numbers. The layout calls it once for the bell; the open panel calls it to refetch its lists.
 */
export function useNotificationLive(changed?: () => void) {
  const { counts, refresh, notificationsOn, mentionsOn } = useNotificationCount()
  const session = useSessionStore()
  const active = computed(() => notificationsOn.value || mentionsOn.value)
  const signature = () => JSON.stringify(counts.value)

  const soon = settle(async () => {
    if (!active.value) return
    await refresh()
    changed?.()
  })
  onRealtime((e) => {
    const type: string = e.type
    if (!HINTS.has(type)) return
    const workspace = (e as { workspace_id?: unknown }).workspace_id
    if (typeof workspace === 'string' && workspace !== session.workspaceId) return
    soon()
  })

  let timer: ReturnType<typeof setTimeout> | undefined
  let over = false
  function schedule() {
    clearTimeout(timer)
    // closed while a poll was on its way: it does not start the next one
    if (!import.meta.client || over) return
    timer = setTimeout(async () => {
      if (active.value && document.visibilityState === 'visible') {
        const before = signature()
        await refresh()
        if (signature() !== before) changed?.()
      }
      schedule()
    }, realtimeConnected.value ? POLL_LIVE_MS : POLL_MS)
  }
  // back on the tab after a while away: ask at once instead of waiting for the next turn
  function onVisible() {
    if (document.visibilityState === 'visible') soon()
  }
  onMounted(() => {
    schedule()
    document.addEventListener('visibilitychange', onVisible)
  })
  onScopeDispose(() => {
    over = true
    clearTimeout(timer)
    if (import.meta.client) document.removeEventListener('visibilitychange', onVisible)
  })
  watch(realtimeConnected, schedule)
  watch([active, () => session.workspaceId], ([on]) => { if (on) void refresh() }, { immediate: true })
}

interface Feed {
  items: ApiNotification[]
  /** New rows held back while the pointer or the keyboard is in the list. */
  incoming: ApiNotification[]
  next: string | null
  loading: boolean
  loaded: boolean
  error: ApiError | null
}
const emptyFeed = (): Feed => ({ items: [], incoming: [], next: null, loading: false, loaded: false, error: null })

/** The panel's lists: one feed per tab, loaded when the tab is first opened. */
export function useNotifications(initial?: NotifyKind) {
  const session = useSessionStore()
  const state = useNotificationCount()
  const { notificationsOn, mentionsOn, unread, mentions } = state
  const { can, enabled, ready } = useNotifyAccess()

  const tabs = computed(() => availableTabs({ notifications: notificationsOn.value, mentions: mentionsOn.value }))
  const asked = ref<NotifyTab>(initial ?? 'all')
  /** The open tab: the one asked for, or the first one this person has. */
  const tab = computed<NotifyTab>({
    get: () => (tabs.value.includes(asked.value) ? asked.value : tabs.value[0] ?? 'all'),
    set: (v) => { asked.value = v },
  })

  const feeds = reactive<Record<NotifyTab, Feed>>({ all: emptyFeed(), mention: emptyFeed(), assignment: emptyFeed(), order: emptyFeed(), system: emptyFeed() })
  const feed = computed(() => feeds[tab.value])
  /** The Mentions tab reads the mentions feed (it has the note's excerpt) wherever the person may open the inbox. */
  const fromMentions = (t: NotifyTab) => t === 'mention' && mentionsOn.value

  // names for the mentions feed (it gives the author's id only): the team list when the role may read it, and
  // every actor a notification named
  const names = reactive(new Map<string, string>())
  let membersFor: string | null = null
  async function loadNames() {
    const workspace = ws()
    if (!workspace || membersFor === workspace || !can('workspace.members.view')) return
    membersFor = workspace
    try {
      for (const m of (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []) if (m.name && m.user_id) names.set(m.user_id, m.name)
      feeds.mention.items = feeds.mention.items.map((n) => (isMentionRow(n) && !n.actor?.name && n.actor && names.has(n.actor.id) ? { ...n, actor: { ...n.actor, name: names.get(n.actor.id) ?? null } } : n))
    } catch {
      // the row says "A teammate"
    }
  }

  // the mentions seen so far, by note: the excerpt of a "mentioned" notification
  const byNote = reactive(new Map<string, InboxMention>())
  const remember = (list: InboxMention[]) => list.forEach((m) => byNote.set(m.note_id, m))
  let excerptsFor: string | null = null
  async function loadExcerpts() {
    const workspace = ws()
    if (!workspace || !mentionsOn.value || excerptsFor === workspace) return
    excerptsFor = workspace
    try {
      remember((await call(useApi().GET('/inbox/mentions', { params: inWorkspace() }))).data)
      for (const t of ['all', 'mention'] as const) if (!fromMentions(t)) feeds[t].items = withExcerpts(feeds[t].items, byNote)
    } catch {
      excerptsFor = null // the row shows without the note's words; asked again with the next page
    }
  }

  async function page(t: NotifyTab, cursor: string | null): Promise<{ rows: ApiNotification[]; next: string | null }> {
    if (fromMentions(t)) {
      const res = await call(useApi().GET('/inbox/mentions', { params: { ...inWorkspace(), query: cursor ? { cursor } : {} } }))
      remember(res.data)
      return { rows: res.data.map((m) => fromMention(m, names)), next: res.meta?.next_cursor ?? null }
    }
    const query = { ...(t === 'all' ? {} : { kind: t }), ...(cursor ? { cursor } : {}) }
    const res = await call(useApi().GET('/notifications', { params: { ...inWorkspace(), query } }))
    for (const n of res.data) if (n.actor?.name) names.set(n.actor.id, n.actor.name)
    if (res.data.some((n) => n.event === 'mentioned' && !byNote.has(noteIdOf(n) ?? ''))) void loadExcerpts()
    return { rows: withExcerpts(res.data, byNote), next: res.meta?.next_cursor ?? null }
  }

  /** Loads a tab's first page, or its next one (`more`). */
  async function load(t: NotifyTab = tab.value, more = false) {
    const f = feeds[t]
    if (f.loading || (more && !f.next) || !tabs.value.includes(t)) return
    const workspace = ws()
    const source = fromMentions(t)
    f.loading = true
    f.error = null
    if (source) void loadNames()
    try {
      const res = await page(t, more ? f.next : null)
      // another workspace, or the tab reads its other source by now: this answer is not for what is shown
      if (ws() !== workspace || fromMentions(t) !== source) return
      f.items = more ? appendPage(f.items, res.rows) : res.rows
      if (!more) f.incoming = []
      f.next = res.next
      f.loaded = true
    } catch (e) {
      if (ws() === workspace) f.error = asApiError(e)
    } finally {
      f.loading = false
    }
  }

  // ---------- news ----------

  const held = ref(false)
  /** The pointer or the keyboard is in the list (true), or has left it: rows held back are added now. */
  function hold(on: boolean) {
    held.value = on
  }
  /** Adds the rows held back to the top of a tab. */
  function showIncoming(t: NotifyTab = tab.value) {
    const f = feeds[t]
    if (!f.incoming.length) return
    f.items = [...f.incoming, ...f.items.filter((n) => !f.incoming.some((x) => x.id === n.id))]
    f.incoming = []
  }
  /** Asks again for the first page of every tab already open, without moving what is on screen. */
  async function refreshFeeds() {
    const workspace = ws()
    await Promise.all(tabs.value.filter((t) => feeds[t].loaded && !feeds[t].loading).map(async (t) => {
      const f = feeds[t]
      try {
        const res = await page(t, null)
        if (ws() !== workspace) return
        if (!f.items.length) {
          f.items = res.rows
          f.next = res.next
          return
        }
        const merged = mergeFresh(f.items, res.rows)
        f.items = merged.items
        f.incoming = merged.incoming
        if (!held.value || t !== tab.value) showIncoming(t)
      } catch {
        // a failed refresh keeps what is shown; the next hint or poll tries again
      }
    }))
  }
  useNotificationLive(() => void refreshFeeds())

  // ---------- reading ----------

  function snapshot() {
    const lists = Object.fromEntries(Object.entries(feeds).map(([k, f]) => [k, { items: f.items, incoming: f.incoming }])) as Record<NotifyTab, Pick<Feed, 'items' | 'incoming'>>
    const counts = { unread: unread.value, mentions: mentions.value }
    const workspace = ws()
    return () => {
      if (ws() !== workspace) return
      for (const [k, v] of Object.entries(lists)) Object.assign(feeds[k as NotifyTab], v)
      unread.value = counts.unread
      mentions.value = counts.mentions
    }
  }

  /**
   * Marks rows read: shown at once, sent, and put back if the request fails (the error is thrown for the caller's
   * toast). A mention and the notification of the same note are read together.
   */
  async function markRead(rows: ApiNotification[]) {
    const fresh = rows.filter((n) => !n.read)
    if (!fresh.length) return
    const notes = new Set(fresh.map(noteIdOf).filter((v): v is string => !!v))
    // every unread row on screen that is one of these, or the other record of the same note
    const all = new Map<string, ApiNotification>()
    for (const f of Object.values(feeds)) for (const n of [...f.items, ...f.incoming]) if (!n.read && (fresh.some((x) => x.id === n.id) || notes.has(noteIdOf(n) ?? ''))) all.set(n.id, n)
    for (const n of fresh) all.set(n.id, n)
    const hit = [...all.values()]
    const notificationIds = hit.filter((n) => !isMentionRow(n)).map((n) => n.id)
    const mentionIds = [...new Set(hit.map(mentionIdOf).filter((v): v is string => !!v))]

    const undo = snapshot()
    const at = new Date().toISOString()
    const ids = new Set(hit.map((n) => n.id))
    for (const f of Object.values(feeds)) {
      f.items = applyRead(f.items, ids, at)
      f.incoming = applyRead(f.incoming, ids, at)
    }
    unread.value = afterReading(unread.value, hit.filter((n) => !isMentionRow(n)).map((n) => n.kind))
    mentions.value = Math.max(0, mentions.value - mentionIds.length)
    try {
      await send(notificationIds.length ? notificationIds.slice(0, 100) : null, mentionIds.length ? mentionIds.slice(0, 100) : null)
    } catch (e) {
      undo()
      throw e
    }
  }

  /** Marks everything read, in both feeds. */
  async function markAllRead() {
    const undo = snapshot()
    const at = new Date().toISOString()
    for (const f of Object.values(feeds)) {
      f.items = applyRead(f.items, 'all', at)
      f.incoming = applyRead(f.incoming, 'all', at)
    }
    if (unread.value) unread.value = { unread: 0, by_kind: { mention: 0, assignment: 0, order: 0, system: 0 } }
    mentions.value = 0
    try {
      await send(notificationsOn.value ? 'all' : null, mentionsOn.value ? 'all' : null)
    } catch (e) {
      undo()
      throw e
    }
  }

  /** The two requests of a read; the counts become the server's. */
  async function send(notifications: string[] | 'all' | null, mentioned: string[] | 'all' | null) {
    const workspace = ws()
    const [n, m] = await Promise.all([
      notifications && notificationsOn.value ? call(useApi().POST('/notifications/read', { params: inWorkspace(), body: notifications === 'all' ? { all: true } : { ids: notifications } })) : null,
      mentioned && mentionsOn.value ? call(useApi().POST('/inbox/mentions/read', { params: inWorkspace(), body: mentioned === 'all' ? { all: true } : { ids: mentioned } })) : null,
    ])
    if (ws() !== workspace) return
    if (n) unread.value = { unread: n.data.unread, by_kind: n.data.by_kind }
    if (m) mentions.value = m.data.unread
  }

  // another workspace: its own lists
  watch(() => session.workspaceId, () => {
    for (const t of Object.keys(feeds) as NotifyTab[]) Object.assign(feeds[t], emptyFeed())
    names.clear()
    byNote.clear()
    membersFor = null
    excerptsFor = null
  })
  // the Mentions tab changes its source when the person's permissions arrive or change: start it again
  watch(mentionsOn, () => {
    Object.assign(feeds.mention, emptyFeed())
    if (tab.value === 'mention' && tabs.value.length) void load('mention')
  })
  // the open tab loads when it is first shown (and again once the person's permissions say which source it reads)
  watch([tab, tabs, () => session.workspaceId], () => {
    if (tabs.value.length && !feed.value.loaded && !feed.value.loading && !feed.value.error) void load()
  }, { immediate: true })

  return {
    tabs, tab, feed, feeds, counts: state.counts, total: state.total, notificationsOn, mentionsOn, ready, held,
    access: { can, enabled },
    load, hold, showIncoming, refreshFeeds, markRead, markAllRead,
  }
}

export type NotificationsFeed = ReturnType<typeof useNotifications>
