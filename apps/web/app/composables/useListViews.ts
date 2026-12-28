import type { components } from '~/types/api'

export interface ViewBody { name: string; filters: ListView['filters']; sort?: ListView['sort']; shared: boolean }

/**
 * The saved views of one list: yours, then those the team shares (`/inbox/views`, `/order-views`). One list for every part of
 * the page that asks, read again when a teammate shares, changes or deletes one. Optional: a list works without its views,
 * so a failed read only keeps what was there.
 */
export function useListViews(list: ViewList) {
  const session = useSessionStore()
  const { t } = useI18n()
  const { can, loaded: permsLoaded } = usePermissions()
  const { enabled, loaded: featuresLoaded } = useFeatures()
  const { nameOf } = useInboxPeople()
  const views = useState<ListView[]>(`views-${list}`, () => [])
  const holds = useState<string | null>(`views-${list}-of`, () => null)
  /** Whose views these are, and what this person may do: with another role other views are usable, or theirs to delete. */
  const wanted = computed(() => {
    if (!session.workspaceId || !permsLoaded.value || !featuresLoaded.value || (list !== 'inbox' && !(can('orders.orders.view') && enabled('orders')))) return null
    return [session.workspaceId, ...['orders.orders.view', 'profit.finance.read', 'workspace.members.manage'].filter(can), ...['risk', 'profit', 'orders'].filter((f) => enabled(f as 'risk'))].join()
  })

  async function read() {
    const asked = wanted.value
    if (!asked) return
    try {
      const { data } = await call<{ data: ListView[] }>(list === 'inbox'
        ? useApi().GET('/inbox/views', { params: inWorkspace() })
        : useApi().GET('/order-views', { params: { ...inWorkspace(), query: { kind: list } } }))
      if (wanted.value !== asked) return
      views.value = data ?? []
      holds.value = asked
    } catch {
      // the views that were here stay
    }
  }
  const reload = () => together(`views-${list}`, read)
  watch(wanted, (now) => {
    if (holds.value === now) return
    if (!now || holds.value?.split(',')[0] !== session.workspaceId) views.value = []
    if (now) void reload()
  }, { immediate: true })
  if (list === 'inbox') useLive('inbox_tools', reload)
  // the area of the orders themselves: in a busy hour it changes all the time
  else useLive('orders', reload, { gap: 5_000 })

  const put = (v: ListView) => { views.value = inViewOrder([...views.value.filter((x) => x.id !== v.id), v]) }
  async function create({ sort, ...body }: ViewBody): Promise<ListView> {
    const { data } = await call<{ data: ListView }>(list === 'inbox'
      ? useApi().POST('/inbox/views', { params: inWorkspace(), body: { ...body, filters: body.filters as components['schemas']['InboxViewFilters'], sort } })
      : useApi().POST('/order-views', { params: inWorkspace(), body: { ...body, kind: list, filters: body.filters as components['schemas']['OrderViewFilters'] } }))
    put(data)
    return data
  }
  /** Only what changed goes out: the rest of a shared view may have changed elsewhere meanwhile. */
  async function update(id: string, { sort, ...change }: Partial<ViewBody>): Promise<ListView> {
    const params = { ...inWorkspace(), path: { view: id } }
    const { data } = await call<{ data: ListView }>(list === 'inbox'
      ? useApi().PATCH('/inbox/views/{view}', { params, body: { ...change, filters: change.filters as components['schemas']['InboxViewFilters'] | undefined, sort } })
      : useApi().PATCH('/order-views/{view}', { params, body: { ...change, filters: change.filters as components['schemas']['OrderViewFilters'] | undefined } }))
    put(data)
    return data
  }
  async function remove(id: string) {
    const params = { ...inWorkspace(), path: { view: id } }
    await call(list === 'inbox' ? useApi().DELETE('/inbox/views/{view}', { params }) : useApi().DELETE('/order-views/{view}', { params }))
    views.value = views.value.filter((v) => v.id !== id)
  }

  /** Who shares a view; empty for your own, and for one whose author left. */
  const authorOf = (v: ListView): string => (v.mine || v.author_left ? '' : nameOf(v.author_id) ?? t('views.teammate'))
  /** That the list on screen is a view of the team's, and whose; empty for a view of your own that nobody else sees. */
  const sharedWords = (v: ListView | null | undefined): string => (!v?.shared ? '' : authorOf(v) ? t('views.by', { name: authorOf(v) }) : t('views.forTeam'))
  return { views, reload, create, update, remove, authorOf, sharedWords }
}
