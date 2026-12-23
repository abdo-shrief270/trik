import { commentAccounts, commentQuery, mergeComments, moveRule, nextPosition, sortRules, type ChannelAccount, type ChannelComment, type CommentFilters, type CommentRule, type RuleBody } from '../utils/comments'

/**
 * The comments inbox (W16): the queue, one open comment and its answers, and the comment rules.
 * Comments have no live event (the Channels module publishes none for them), so the queue and the open comment are
 * refreshed on a slow poll while the tab is visible, and after every action.
 */
const asError = (e: unknown) => (e instanceof ApiError ? e : new ApiError(toProblem(0, null)))

/** Runs `fn` every `ms` while the tab is visible. */
function useVisiblePoll(fn: () => unknown, ms: number) {
  let timer: ReturnType<typeof setInterval> | undefined
  onMounted(() => {
    timer = setInterval(() => document.visibilityState === 'visible' && fn(), ms)
  })
  onBeforeUnmount(() => clearInterval(timer))
}

/** The queue for a set of filters: cursor pages, refreshed every 20 s without losing the loaded pages. */
export function useCommentList(filters: Ref<CommentFilters>, opts: { enabled?: () => boolean; keep?: () => string | null } = {}) {
  const items = ref<ChannelComment[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const loadingMore = ref(false)
  const error = ref<ApiError | null>(null)
  const moreFailed = ref(false)
  /** Every open comment of the workspace, whatever the filters (null before the first answer). */
  const total = ref<number | null>(null)
  const on = () => opts.enabled?.() !== false

  async function page(cursor?: string) {
    const res = await call(useApi().GET('/channels/comments', { params: { ...inWorkspace(), query: { ...commentQuery(filters.value), per_page: 30, ...(cursor ? { cursor } : {}) } } }))
    return { data: res.data ?? [], next: res.meta?.next_cursor ?? null, open: res.meta?.open ?? null }
  }

  // each (re)load has a number: a slow answer for the filter before this one is dropped
  let run = 0
  async function reload() {
    const mine = ++run
    items.value = []
    next.value = null
    error.value = null
    moreFailed.value = false
    if (!on()) return
    loading.value = true
    try {
      const r = await page()
      if (mine !== run) return
      items.value = r.data
      next.value = r.next
      total.value = r.open
    } catch (e) {
      if (mine === run) error.value = asError(e)
    } finally {
      if (mine === run) loading.value = false
    }
  }

  async function loadMore() {
    if (!next.value || loadingMore.value) return
    const mine = run
    loadingMore.value = true
    moreFailed.value = false
    try {
      const r = await page(next.value)
      if (mine !== run) return
      items.value = [...items.value, ...r.data.filter((c) => !items.value.some((x) => x.id === c.id))]
      next.value = r.next
    } catch {
      if (mine === run) moreFailed.value = true
    } finally {
      loadingMore.value = false
    }
  }

  /** Background refresh: the first page merged into what is loaded. A failure is silent (the next one tries again). */
  async function refresh() {
    if (!on() || loading.value || error.value) return
    const mine = run
    try {
      const r = await page()
      if (mine !== run) return
      total.value = r.open
      items.value = mergeComments(r.data, items.value, opts.keep?.() ?? null)
      if (items.value.length <= r.data.length) next.value = r.next
    } catch {
      // not worth an error on screen
    }
  }

  function patchLocal(c: ChannelComment) {
    const i = items.value.findIndex((x) => x.id === c.id)
    if (i >= 0) items.value[i] = c
  }

  watch(() => useSessionStore().workspaceId, () => (total.value = null))
  watch([() => JSON.stringify(filters.value), () => useSessionStore().workspaceId, on], reload, { immediate: true })
  useVisiblePoll(refresh, 20_000)
  onRealtime((e) => e.type === 'resync' && void refresh())

  return { items, hasMore: computed(() => !!next.value), loading, loadingMore, moreFailed, error, total, reload, loadMore, refresh, patchLocal }
}

/**
 * One open comment. It shows at once from the queue's row (`seed`) and is read again from the API, so a comment
 * opened from a link, or one that left the queue after its answer, still shows.
 */
export function useComment(id: Ref<string | null>, seed: (id: string) => ChannelComment | undefined, onChange: (c: ChannelComment) => void = () => {}) {
  const comment = ref<ChannelComment | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  const path = (cid: string) => ({ ...inWorkspace(), path: { comment: cid } })

  function set(c: ChannelComment | undefined) {
    if (!c || c.id !== id.value) return
    comment.value = c
    onChange(c)
  }

  async function load(quiet = false) {
    const cid = id.value
    if (!cid) return
    if (!quiet) loading.value = true
    try {
      const res = await call(useApi().GET('/channels/comments/{comment}', { params: path(cid) }))
      if (id.value !== cid) return
      error.value = null
      set(res.data)
    } catch (e) {
      // a failed background refresh keeps what is on screen
      if (id.value === cid && (!quiet || (e instanceof ApiError && e.status === 404))) error.value = asError(e)
    } finally {
      if (id.value === cid) loading.value = false
    }
  }

  watch([id, () => useSessionStore().workspaceId], () => {
    error.value = null
    comment.value = id.value ? seed(id.value) ?? null : null
    void load(!!comment.value)
  }, { immediate: true })
  useVisiblePoll(() => comment.value && void load(true), 20_000)

  // One attempt per answer: the same text tried again after a network or gateway failure keeps its Idempotency-Key.
  const answer = useAttempt(async (key: string, cid: string, mode: 'public' | 'private', text: string) => {
    const params = { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { comment: cid } }
    const res = mode === 'public'
      ? await call(useApi().POST('/channels/comments/{comment}/reply', { params, body: { text } }))
      : await call(useApi().POST('/channels/comments/{comment}/private-reply', { params, body: { text } }))
    return res.data
  })
  /** Sends the public reply or the private message. Resolves to false when one is already on its way. */
  async function reply(mode: 'public' | 'private', text: string): Promise<boolean> {
    const cid = id.value
    if (!cid) return false
    const res = await answer.run(cid, mode, text)
    if (res === undefined) return false
    set(res)
    return true
  }

  async function hide(hidden: boolean) {
    const cid = id.value
    if (!cid) return
    set((await call(useApi().POST('/channels/comments/{comment}/hide', { params: path(cid), body: { hidden } }))).data)
  }

  async function setStatus(status: 'open' | 'done') {
    const cid = id.value
    if (!cid) return
    set((await call(useApi().PATCH('/channels/comments/{comment}', { params: path(cid), body: { status } }))).data)
  }

  return { comment, loading, error, sending: answer.busy, load, reply, hide, setStatus }
}

/** The comment rules, in the order they are tried. Reading needs `channels.comments.view`, changing `channels.comments.rules`. */
export function useCommentRules(enabled: () => boolean = () => true) {
  const rules = ref<CommentRule[]>([])
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref<ApiError | null>(null)
  let run = 0
  const path = (rule: string) => ({ ...inWorkspace(), path: { rule } })

  async function load() {
    if (!enabled()) {
      rules.value = []
      loaded.value = false
      return
    }
    loading.value = true
    const mine = ++run
    try {
      const data = sortRules((await call(useApi().GET('/channels/comment-rules', { params: inWorkspace() }))).data ?? [])
      if (mine !== run) return // another workspace's rules by now
      rules.value = data
      error.value = null
      loaded.value = true
    } catch (e) {
      if (mine === run) error.value = asError(e)
    } finally {
      if (mine === run) loading.value = false
    }
  }
  watch([() => useSessionStore().workspaceId, enabled], () => {
    run++
    rules.value = []
    loading.value = false
    void load()
  }, { immediate: true })

  const put = (r: CommentRule | undefined) => {
    if (r) rules.value = sortRules([...rules.value.filter((x) => x.id !== r.id), r])
  }

  async function create(body: RuleBody | Omit<RuleBody, 'account_id'>) {
    put((await call(useApi().POST('/channels/comment-rules', { params: inWorkspaceOnce(), body: { ...body, position: nextPosition(rules.value) } }))).data)
  }
  async function update(id: string, body: Partial<RuleBody>) {
    put((await call(useApi().PATCH('/channels/comment-rules/{rule}', { params: path(id), body }))).data)
  }
  async function remove(id: string) {
    await call(useApi().DELETE('/channels/comment-rules/{rule}', { params: path(id) }))
    rules.value = rules.value.filter((r) => r.id !== id)
  }
  /**
   * One place up or down: the list moves at once, then each rule whose position changed is saved. If a save fails
   * the list is read again, so what is shown is what the API will run.
   */
  async function move(id: string, delta: 1 | -1) {
    const plan = moveRule(rules.value, id, delta)
    if (!plan) return
    rules.value = plan.order
    try {
      for (const p of plan.patches) await call(useApi().PATCH('/channels/comment-rules/{rule}', { params: path(p.id), body: { position: p.position } }))
    } catch (e) {
      await load()
      throw e
    }
  }

  return { rules, loading, loaded, error, load, create, update, remove, move }
}

/**
 * The Pages and Instagram accounts comments come from, for the filter and the names. Listing them needs
 * `channels.accounts.view` (agents do not have it): without it, or when it fails, the list is empty and the screen
 * falls back to the channel alone.
 */
export function useCommentAccounts(enabled: () => boolean) {
  const session = useSessionStore()
  const { data } = useAsyncData(
    () => `comment-accounts:${session.workspaceId}:${enabled()}`,
    async (): Promise<ChannelAccount[]> => {
      if (!enabled()) return []
      try {
        return commentAccounts((await call(useApi().GET('/channels/accounts', { params: inWorkspace() }))).data ?? [])
      } catch {
        return []
      }
    },
    { watch: [() => session.workspaceId, enabled], default: () => [] },
  )
  const byId = (id: string | null | undefined) => (id ? data.value.find((a) => a.id === id) ?? null : null)
  return { accounts: data, byId }
}
