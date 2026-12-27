import type { ContactProfile } from '../../contacts/utils/customers'
import {
  MERGE_FEATURE, MERGE_PERMISSION, mergeErrorKey, mergeRows, mergeWarnings, suggestKeeper,
  type ContactMerge, type CrmCustomer, type DuplicateCandidate, type DuplicatePair, type MergeResult, type PairStatus,
} from '../utils/merge'

/**
 * Review and merge two customers, and undo (W63; #273, #236). Everything here is behind the `crm` feature and
 * `contacts.contacts.merge`: `useMergeAccess()` is the courtesy check, the API refuses too (403, 404), and every
 * loader below treats that refusal as "nothing to show", never as a broken screen.
 */
export function useMergeAccess() {
  const { can, loaded } = usePermissions()
  const { view, loaded: featuresLoaded } = useFeatures()
  const feature = computed(() => view(MERGE_FEATURE))
  const permitted = computed(() => can(MERGE_PERMISSION))
  return {
    /** How the feature shows for this workspace: `on`, `locked`, `coming_soon` or `hidden`. */
    feature,
    permitted,
    /** Show the merge controls. */
    allowed: computed(() => permitted.value && feature.value === 'on'),
    ready: computed(() => loaded.value && featuresLoaded.value),
  }
}

const asError = (e: unknown): ApiError => (e instanceof ApiError ? e : new ApiError(toProblem(0, null)))
/** A refusal that means "not for you, or not turned on": the control hides instead of showing an error. */
const isRefusal = (e: ApiError): boolean => e.problem.status === 403 || e.problem.status === 404

/** The words for a failed merge, undo, dismissal or scan. */
export function useMergeError() {
  const { t } = useI18n()
  return (e: unknown): string => {
    const problem = asError(e).problem
    return t(mergeErrorKey(problem) ?? problemMessageKey(problem))
  }
}

/** One customer's possible duplicates, read live (GET /contacts/{contact}/duplicates) while `active`. */
export function useDuplicateCandidates(id: () => string | null | undefined, active: () => boolean = () => true) {
  const session = useSessionStore()
  const { allowed } = useMergeAccess()
  const candidates = ref<DuplicateCandidate[]>([])
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  const loadedFor = ref<string | null>(null)

  async function reload() {
    const contact = id()
    error.value = null
    if (!contact || !allowed.value || !active()) {
      candidates.value = []
      loadedFor.value = null
      return
    }
    loading.value = true
    try {
      const data = (await call(useApi().GET('/contacts/{contact}/duplicates', { params: { ...inWorkspace(), path: { contact } } }))).data ?? []
      if (id() !== contact) return
      candidates.value = data.filter((c) => !!c.contact?.id)
      loadedFor.value = contact
    } catch (e) {
      if (id() !== contact) return
      candidates.value = []
      loadedFor.value = contact
      error.value = isRefusal(asError(e)) ? null : asError(e)
    } finally {
      if (id() === contact) loading.value = false
    }
  }
  watch([id, allowed, active, () => session.workspaceId], reload, { immediate: true })
  return { candidates, loading, error, loaded: computed(() => !!id() && loadedFor.value === id()), reload }
}

/**
 * The two profiles of a pair, who keeps the profile, and what the merge will do. The suggestion (more orders, then
 * known for longer) is made once per pair, before anything is drawn; after that only "Swap" changes it.
 */
export function useMergeReview(pair: () => readonly [CrmCustomer, CrmCustomer] | null) {
  const { defs, reload: reloadDefs } = useContactAttributes()
  const profiles = ref<[ContactProfile, ContactProfile] | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  const keeperSide = ref<0 | 1>(0)
  const key = computed(() => pair()?.map((c) => c.id).join(':') ?? '')

  async function load() {
    const current = pair()
    const wanted = key.value
    profiles.value = null
    error.value = null
    if (!current) return
    loading.value = true
    try {
      const get = (contact: string) => call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))
      const [a, b] = await Promise.all([get(current[0].id), get(current[1].id)])
      if (key.value !== wanted) return
      keeperSide.value = suggestKeeper(a.data, b.data) === 'a' ? 0 : 1
      profiles.value = [a.data, b.data]
    } catch (e) {
      if (key.value === wanted) error.value = asError(e)
    } finally {
      if (key.value === wanted) loading.value = false
    }
  }
  watch(key, () => void load(), { immediate: true })
  onMounted(() => { if (!defs.value.length) void reloadDefs() })

  const keeper = computed(() => profiles.value?.[keeperSide.value] ?? null)
  const other = computed(() => profiles.value?.[keeperSide.value === 0 ? 1 : 0] ?? null)
  return {
    loading, error, keeper, other, reload: load,
    swap: () => { keeperSide.value = keeperSide.value === 0 ? 1 : 0 },
    rows: computed(() => (keeper.value && other.value ? mergeRows(keeper.value, other.value, defs.value) : [])),
    warnings: computed(() => (keeper.value && other.value ? mergeWarnings(keeper.value, other.value) : [])),
  }
}

/**
 * The writes. `merge` sends an Idempotency-Key and reuses it when the same two customers are retried after a
 * network failure (`useAttempt`), so a slow answer never merges twice. Each throws the `ApiError`.
 */
export function useMergeActions() {
  const merge = useAttempt(async (key: string, keeperId: string, otherId: string): Promise<MergeResult> => {
    const res = await call(useApi().POST('/contacts/{contact}/merge', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { contact: keeperId } },
      body: { source_id: otherId },
    }))
    return res.data
  })
  const undoing = ref<string | null>(null)
  async function undo(mergeId: string): Promise<boolean> {
    if (undoing.value) return false
    undoing.value = mergeId
    try {
      await call(useApi().POST('/crm/merges/{merge}/undo', { params: { ...inWorkspace(), path: { merge: mergeId } } }))
      return true
    } finally {
      undoing.value = null
    }
  }
  const dismissing = ref(false)
  async function dismiss(pairId: string): Promise<boolean> {
    if (dismissing.value) return false
    dismissing.value = true
    try {
      await call(useApi().POST('/crm/duplicates/{pair}/dismiss', { params: { ...inWorkspace(), path: { pair: pairId } } }))
      return true
    } finally {
      dismissing.value = false
    }
  }
  const scanning = ref(false)
  async function scan(): Promise<boolean> {
    if (scanning.value) return false
    scanning.value = true
    try {
      await call(useApi().POST('/crm/duplicates/scan', { params: inWorkspace() }))
      return true
    } finally {
      scanning.value = false
    }
  }
  return { merge, undo, undoing: readonly(undoing), dismiss, dismissing: readonly(dismissing), scan, scanning: readonly(scanning) }
}

/**
 * Names of customers seen on these screens, by id, for the session. A past merge only carries ids
 * (GET /crm/merges): the customer that stayed is read once, and the one merged in is known only when this browser
 * saw it (in a pair, or because the merge was made here), since the API hides a merged profile.
 */
export function useMergeNames() {
  const names = useState<Record<string, string | null>>('merge:names', () => ({}))
  const { can } = usePermissions()
  const asked = new Set<string>()
  function remember(customers: readonly (Pick<CrmCustomer, 'id' | 'name'> | null | undefined)[]) {
    const next = { ...names.value }
    for (const c of customers) if (c?.id) next[c.id] = c.name ?? next[c.id] ?? null
    names.value = next
  }
  async function fetchKeepers(ids: readonly string[]) {
    if (!can('contacts.contacts.view')) return
    const missing = [...new Set(ids)].filter((id) => !(id in names.value) && !asked.has(id))
    missing.forEach((id) => asked.add(id))
    await Promise.all(missing.map(async (contact) => {
      try {
        const data = (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))).data
        remember([data])
      } catch {
        // the row shows without a name
      }
    }))
  }
  return { names, remember, fetchKeepers }
}

/** Recent merges, newest first (GET /crm/merges), with the names the screen can find and who merged. */
export function useMergeHistory(active: () => boolean = () => true, pageSize = 5) {
  const session = useSessionStore()
  const { allowed } = useMergeAccess()
  const { names, remember, fetchKeepers } = useMergeNames()
  const merges = ref<ContactMerge[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const loadingMore = ref(false)
  const error = ref<ApiError | null>(null)
  const members = ref<Record<string, string>>({})

  async function page(before?: string) {
    const res = await call(useApi().GET('/crm/merges', { params: { ...inWorkspace(), query: { per_page: pageSize, ...(before ? { before } : {}) } } }))
    void fetchKeepers((res.data ?? []).map((m) => m.target_id))
    return res
  }
  async function reload() {
    error.value = null
    if (!allowed.value || !active()) {
      merges.value = []
      next.value = null
      return
    }
    const ws = session.workspaceId
    loading.value = true
    try {
      const res = await page()
      if (session.workspaceId !== ws) return
      merges.value = res.data ?? []
      next.value = res.meta?.next_before ?? null
    } catch (e) {
      if (session.workspaceId !== ws) return
      merges.value = []
      next.value = null
      error.value = isRefusal(asError(e)) ? null : asError(e)
    } finally {
      loading.value = false
    }
    if (merges.value.some((m) => m.merged_by) && !Object.keys(members.value).length) void loadMembers()
  }
  async function more() {
    if (!next.value || loadingMore.value) return
    loadingMore.value = true
    try {
      const res = await page(next.value)
      const seen = new Set(merges.value.map((m) => m.id))
      merges.value = [...merges.value, ...(res.data ?? []).filter((m) => !seen.has(m.id))]
      next.value = res.meta?.next_before ?? null
    } catch (e) {
      error.value = asError(e)
    } finally {
      loadingMore.value = false
    }
  }
  async function loadMembers() {
    try {
      const list = (await call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ?? []
      members.value = Object.fromEntries(list.map((m) => [m.user_id, m.name]))
    } catch {
      // rows show without "by …"
    }
  }
  /** A merge made on this screen: shown at once, before the list is read again. */
  function add(result: MergeResult, keeper: Pick<CrmCustomer, 'id' | 'name'>, other: Pick<CrmCustomer, 'id' | 'name'>, by: string | null) {
    remember([keeper, other])
    merges.value = [
      { id: result.id, target_id: result.target_id, source_id: result.source_id, merged_by: by, created_at: new Date().toISOString(), undo_until: result.undo_until, undone_at: null, can_undo: true },
      ...merges.value.filter((m) => m.id !== result.id),
    ]
  }
  const markUndone = (mergeId: string) => {
    merges.value = merges.value.map((m) => (m.id === mergeId ? { ...m, undone_at: new Date().toISOString(), can_undo: false } : m))
  }
  watch([allowed, active, () => session.workspaceId], reload, { immediate: true })
  return { merges, names, members, loading, loadingMore, error, hasMore: computed(() => !!next.value), reload, more, add, markUndone }
}

/** The workspace's suggested pairs of one status, best match first (GET /crm/duplicates), in cursor pages. */
export function useDuplicatePairs(status: () => PairStatus) {
  const session = useSessionStore()
  const { allowed } = useMergeAccess()
  const { remember } = useMergeNames()
  const pairs = ref<DuplicatePair[]>([])
  const cursor = ref<string | null>(null)
  const loading = ref(true)
  const loadingMore = ref(false)
  const error = ref<ApiError | null>(null)
  /** Pairs per tab, and when Trik last looked (null: it never did, or the first answer is not here). */
  const totals = ref<Record<PairStatus, number> | null>(null)
  const lastScan = ref<{ at: string; customers: number } | null>(null)
  /** The API said the feature is not on (404) or the role may not (403): the page shows that, not an error. */
  const refused = ref<'permission' | 'feature' | null>(null)
  let run = 0

  async function page(after?: string) {
    const res = await call(useApi().GET('/crm/duplicates', { params: { ...inWorkspace(), query: { status: status(), per_page: 25, ...(after ? { cursor: after } : {}) } } }))
    remember((res.data ?? []).flatMap((p) => p.contacts))
    return res
  }
  async function reload() {
    const mine = ++run
    error.value = null
    refused.value = null
    if (!allowed.value) {
      pairs.value = []
      cursor.value = null
      loading.value = false
      return
    }
    loading.value = true
    try {
      const res = await page()
      if (mine !== run) return
      pairs.value = res.data ?? []
      cursor.value = res.meta?.next_cursor ?? null
      totals.value = res.meta?.totals ?? null
      lastScan.value = res.meta?.last_scan ?? null
    } catch (e) {
      if (mine !== run) return
      pairs.value = []
      cursor.value = null
      const problem = asError(e).problem
      if (problem.status === 403) refused.value = 'permission'
      else if (problem.status === 404) refused.value = 'feature'
      else error.value = asError(e)
    } finally {
      if (mine === run) loading.value = false
    }
  }
  async function more() {
    if (!cursor.value || loadingMore.value) return
    const mine = run
    loadingMore.value = true
    try {
      const res = await page(cursor.value)
      if (mine !== run) return
      const seen = new Set(pairs.value.map((p) => p.id))
      pairs.value = [...pairs.value, ...(res.data ?? []).filter((p) => !seen.has(p.id))]
      cursor.value = res.meta?.next_cursor ?? null
    } catch (e) {
      if (mine === run) error.value = asError(e)
    } finally {
      loadingMore.value = false
    }
  }
  /** A pair just decided: out of this tab, and out of its number (the next answer has the real ones). */
  const remove = (id: string) => {
    if (totals.value && pairs.value.some((p) => p.id === id)) totals.value = { ...totals.value, [status()]: Math.max(0, totals.value[status()] - 1) }
    pairs.value = pairs.value.filter((p) => p.id !== id)
  }
  /**
   * A scan was just queued. The live area `duplicates` says when it is done; while live updates are away: look a few times, further
   * and further apart, until the time of the last scan moves, then show what it found. Leaving the page, the tab or the workspace ends it.
   */
  const SCAN_LOOKS = [2, 3, 5, 10, 20, 40, 60]
  let look: ReturnType<typeof setTimeout> | undefined
  function followScan() {
    clearTimeout(look)
    const before = lastScan.value?.at ?? null
    const next = (at: number) => {
      const seconds = SCAN_LOOKS[at]
      if (seconds === undefined) return
      look = setTimeout(async () => {
        if (liveConnected.value) return next(at + 1)
        const mine = run
        const last = (await page().catch(() => null))?.meta?.last_scan?.at ?? before
        if (last === before || mine !== run) return next(at + 1)
        await reload()
      }, seconds * 1000)
    }
    next(0)
  }
  onScopeDispose(() => clearTimeout(look))
  // a scan found something, a teammate merged or dismissed a pair
  useLive('duplicates', async () => {
    const mine = run
    if (loading.value || loadingMore.value || error.value || refused.value) return
    const res = await page()
    if (mine !== run) return
    const fresh = res.data ?? []
    if (pairs.value.length <= fresh.length) cursor.value = res.meta?.next_cursor ?? null
    pairs.value = firstPageOver(pairs.value, fresh, !!res.meta?.next_cursor)
    totals.value = res.meta?.totals ?? null
    lastScan.value = res.meta?.last_scan ?? null
  }, { gap: 2_000, when: () => allowed.value })
  watch([status, allowed, () => session.workspaceId], () => { clearTimeout(look); void reload() }, { immediate: true })
  return { followScan, pairs, totals, lastScan, loading, loadingMore, error, refused, hasMore: computed(() => !!cursor.value), reload, more, remove }
}
