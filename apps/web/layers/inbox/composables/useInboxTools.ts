import type { components } from '~/types/api'
import { createHeartbeat, othersPresent, type PresenceState, type ViewFilters, type Viewer } from '../utils/tools'

export type InboxTag = components['schemas']['InboxTag']
export type InboxView = components['schemas']['InboxView']
export type InboxMention = components['schemas']['InboxMention']
export type QuickReply = components['schemas']['QuickReply']
export type BulkResult = components['schemas']['InboxBulkResult']
export type BulkBody = NonNullable<import('~/types/api').paths['/inbox/conversations/bulk']['post']['requestBody']>['content']['application/json']

const ws = () => useSessionStore().workspaceId

/** The workspace's tag catalogue, shared by every screen that shows tags; refetched on `tags.updated`. */
export function useInboxTags() {
  const tags = useState<InboxTag[]>('inbox-tags', () => [])
  const owner = useState<string | null>('inbox-tags-ws', () => null)
  async function load() {
    const workspace = ws()
    try {
      const data = (await call(useApi().GET('/inbox/tags', { params: inWorkspace() }))).data ?? []
      if (workspace === ws()) {
        tags.value = data
        owner.value = workspace
      }
    } catch {
      // the catalogue is a convenience: without it the tags of each conversation still show
    }
  }
  watch(ws, (id) => {
    if (!id || owner.value === id) return
    tags.value = []
    void load()
  }, { immediate: true })
  const soon = settle(() => together('inbox-tags', load))
  onRealtime((e) => (e.type === 'tags.updated' || e.type === 'resync') && soon())
  return { tags, reload: load }
}

/** Your saved views (up to 20, yours alone). */
export function useSavedViews() {
  const views = useState<InboxView[]>('inbox-views', () => [])
  const owner = useState<string | null>('inbox-views-ws', () => null)
  async function load() {
    const workspace = ws()
    try {
      const data = (await call(useApi().GET('/inbox/views', { params: inWorkspace() }))).data ?? []
      if (workspace === ws()) {
        views.value = data
        owner.value = workspace
      }
    } catch {
      // saved views are optional: the built-in queues always work
    }
  }
  watch(ws, (id) => {
    if (!id || owner.value === id) return
    views.value = []
    void load()
  }, { immediate: true })
  useLive('inbox_tools', () => together('inbox-views', load))
  const byName = (list: InboxView[]) => [...list].sort((a, b) => a.name.localeCompare(b.name))
  async function create(name: string, filters: ViewFilters, sort: InboxView['sort'] = 'newest') {
    const res = await call(useApi().POST('/inbox/views', { params: inWorkspace(), body: { name, filters, sort } }))
    views.value = byName([...views.value, res.data])
    return res.data
  }
  async function rename(id: string, name: string) {
    const res = await call(useApi().PATCH('/inbox/views/{view}', { params: { ...inWorkspace(), path: { view: id } }, body: { name } }))
    views.value = byName(views.value.map((v) => (v.id === id ? res.data : v)))
  }
  async function remove(id: string) {
    await call(useApi().DELETE('/inbox/views/{view}', { params: { ...inWorkspace(), path: { view: id } } }))
    views.value = views.value.filter((v) => v.id !== id)
  }
  return { views, create, rename, remove }
}

/** How many notes mention you and are unread: one number for the rail, the phone top bar and the inbox. */
export function useMentionCount() {
  const count = useState<number>('inbox-mentions-unread', () => 0)
  async function refresh() {
    const workspace = ws()
    if (!workspace) return
    try {
      const { unread } = (await call(useApi().GET('/inbox/mentions/unread-count', { params: inWorkspace() }))).data
      if (ws() === workspace) count.value = unread
    } catch {
      // not rolled out here, or no permission: no badge
      if (ws() === workspace) count.value = 0
    }
  }
  return { count, refresh }
}

/** The mentions feed: where you were mentioned, newest first; mark one, some or all read. */
export function useMentions() {
  const { count } = useMentionCount()
  const items = ref<InboxMention[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  async function load(more = false) {
    if (loading.value || (more && !next.value)) return
    loading.value = true
    error.value = null
    try {
      const res = await call(useApi().GET('/inbox/mentions', { params: { ...inWorkspace(), query: more && next.value ? { cursor: next.value } : {} } }))
      items.value = more ? [...items.value, ...res.data.filter((m) => !items.value.some((x) => x.id === m.id))] : res.data
      next.value = res.meta?.next_cursor ?? null
    } catch (e) {
      error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      loading.value = false
    }
  }
  async function markRead(ids: string[] | 'all') {
    if (ids !== 'all' && !ids.length) return
    const res = await call(useApi().POST('/inbox/mentions/read', { params: inWorkspace(), body: ids === 'all' ? { all: true } : { ids: ids.slice(0, 100) } }))
    count.value = res.data.unread
    const at = new Date().toISOString()
    items.value = items.value.map((m) => (ids === 'all' || ids.includes(m.id) ? { ...m, read_at: m.read_at ?? at } : m))
  }
  return { items, hasMore: computed(() => !!next.value), loading, error, load, markRead }
}

/**
 * Who else has this conversation open (#63). Sends the heartbeat while it is open and the tab is visible, `left` on
 * leaving, and keeps the viewers from each answer and from `presence.updated`. Best effort: a failed beat is silent.
 */
export function usePresence(id: Ref<string | null>) {
  const viewers = ref<Viewer[]>([])
  const now = ref(Date.now())
  const me = () => useSessionStore().user?.id ?? null

  async function send(conversation: string, state: PresenceState) {
    try {
      const res = await call(useApi().POST('/inbox/conversations/{conversation}/presence', { params: { ...inWorkspace(), path: { conversation } }, body: { state }, keepalive: state === 'left' }))
      if (state !== 'left' && id.value === conversation) viewers.value = res.data ?? []
    } catch {
      // presence is a hint: never an error on screen
    }
  }
  const heart = createHeartbeat((c, s) => void send(c, s))
  const onVisibility = () => heart.setVisible(document.visibilityState === 'visible')
  // a `left` beat as the tab closes (unmount hooks don't run then)
  const onHide = () => heart.close()
  let tick: ReturnType<typeof setInterval> | undefined

  onMounted(() => {
    heart.setVisible(document.visibilityState === 'visible')
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('pagehide', onHide)
    // expiry is 20 s after someone's last beat: drop them on our own clock too, when no event says they left
    tick = setInterval(() => (now.value = Date.now()), 5_000)
    watch(id, (c) => {
      viewers.value = []
      heart.open(c)
    }, { immediate: true })
  })
  onBeforeUnmount(() => {
    clearInterval(tick)
    document.removeEventListener('visibilitychange', onVisibility)
    window.removeEventListener('pagehide', onHide)
    heart.close()
  })
  onRealtime((e) => {
    if (e.type === 'presence.updated' && e.conversation_id === id.value) viewers.value = e.viewers
  })

  return { others: computed(() => othersPresent(viewers.value, me(), now.value)), setTyping: (v: boolean) => heart.setTyping(v) }
}

/** The quick replies this person can use (the team's and their own), loaded once per workspace and on demand. */
export function useQuickReplies() {
  const list = useState<QuickReply[]>('inbox-quick-replies', () => [])
  const owner = useState<string | null>('inbox-quick-replies-ws', () => null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  async function load(force = false) {
    const workspace = ws()
    if (!workspace || loading.value || (!force && owner.value === workspace)) return
    loading.value = true
    error.value = null
    try {
      const data = (await call(useApi().GET('/inbox/quick-replies', { params: inWorkspace() }))).data ?? []
      if (workspace === ws()) {
        list.value = data
        owner.value = workspace
      }
    } catch (e) {
      error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      loading.value = false
    }
  }
  useLive('inbox_tools', () => together('inbox-quick-replies', () => load(true)), { when: () => !!owner.value && owner.value === ws() })
  /** Fills a quick reply in for this customer (counts as a use). Throws ApiError: 409 window-closed outside the window. */
  async function render(conversation: string, quickReply: string, language: 'ar' | 'en') {
    const res = await call(useApi().POST('/inbox/conversations/{conversation}/quick-replies/{quickReply}/render', {
      params: { ...inWorkspace(), path: { conversation, quickReply } }, body: { language },
    }))
    list.value = list.value.map((r) => (r.id === quickReply ? { ...r, usage_count: r.usage_count + 1 } : r))
    return res.data
  }
  return { list, loading, error, load, render }
}

/** One bulk request (one Idempotency-Key per attempt: the caller keeps it when the same request is tried again). */
export async function bulkAct(body: BulkBody, key: string): Promise<BulkResult[]> {
  const res = await call(useApi().POST('/inbox/conversations/bulk', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body }))
  return res.data ?? []
}
