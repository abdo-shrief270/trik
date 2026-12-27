<script setup lang="ts">
import type { components } from '~/types/api'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import type { Deal } from '../../utils/deals'
import { groupTasks, whenQuery, type Task, type TaskWhen } from '../../utils/tasks'

/**
 * Follow-up tasks (W15; #272): what this person (or everyone) has to do, overdue first, then today, the next seven
 * days and later. `?owner=all`, `?when=`, `?status=`; `?task=<id>` opens one, `?deal=` / `?contact=` start one for it.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const { members, nameOf } = useInboxPeople()
const explain = useCrmError()
const phone = useMediaQuery('(max-width: 47.99rem)', false)
useHead({ title: () => `${t('crm.tasks.title')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.tasks.view'))
const mayManage = computed(() => can('contacts.tasks.manage') && !session.suspended)
const mayAssign = computed(() => can('contacts.tasks.assign'))
/** Your own tasks, or ones you gave; anyone's for someone who assigns (the API's rule, `not-task-owner`). */
const mayEdit = (x: Task) => mayManage.value && (mayAssign.value || x.owner_id === session.user?.id || x.created_by === session.user?.id)
const num = (n: number) => formatNumber(n, locale.value)
const text = (v: unknown) => (typeof v === 'string' && v ? v : undefined)
const setQuery = (q: Record<string, string | undefined>) => router.replace({ query: { ...route.query, ...q } })

const owner = computed(() => text(route.query.owner) ?? 'me')
const status = computed({
  get: () => { const s = text(route.query.status); return s === 'done' || s === 'cancelled' ? s : 'open' },
  set: (s: string) => void setQuery({ status: s === 'open' ? undefined : s, when: undefined }),
})
const when = computed<TaskWhen | null>(() => { const w = text(route.query.when); return status.value === 'open' && (w === 'overdue' || w === 'today' || w === 'week') ? w : null })

const list = useCursorPages<Task>(async (cursor) => {
  const res = await call(useApi().GET('/crm/tasks', { params: { ...inWorkspace(), query: { status: status.value as 'open' | 'done' | 'cancelled', per_page: 50, ...(owner.value === 'all' ? {} : { owner: owner.value }), ...whenQuery(when.value, new Date(), timeZone.value), ...(cursor ? { cursor } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}, () => [owner.value, status.value, when.value, session.workspaceId, allowed.value, timeZone.value].join(), () => allowed.value, ['tasks'])
const { rows, loading, error } = list
const waiting = useDelayedLoading(() => loading.value)
/** A page left open: a task turns overdue, and tomorrow's become today's, without a reload. */
const clock = useMinuteClock()
const now = computed(() => new Date(clock.value))
const groups = computed(() => (status.value === 'open' ? groupTasks(rows.value, now.value, timeZone.value) : rows.value.length ? [{ id: status.value, tasks: [...rows.value] }] : []))
const whole = computed(() => status.value === 'open' && !when.value && !loading.value && !error.value && !list.hasMore.value)
/** "6 open for you, 2 overdue": only when every open task is on screen, so the numbers are true. */
const summary = computed(() => {
  if (!whole.value) return ''
  const overdue = groups.value.find((g) => g.id === 'overdue')?.tasks.length ?? 0
  return [t(owner.value === 'me' ? 'crm.tasks.openMine' : 'crm.tasks.open', { n: num(rows.value.length) }), overdue ? t('crm.tasks.overdueN', { n: num(overdue) }) : ''].filter(Boolean).join(' · ')
})

// the deals the rows name (the list has only their ids)
const deals = useNamed<Deal>(async (deal) => (await call(useApi().GET('/crm/deals/{deal}', { params: { ...inWorkspace(), path: { deal } } }))).data)
const mayDeals = computed(() => can('contacts.deals.view'))
watch([rows, mayDeals], () => { if (mayDeals.value) void deals.ask(rows.value.slice(0, 50).map((x) => x.deal_id)) }, { immediate: true })
const dealOf = (x: Task) => (x.deal_id ? deals.found.get(x.deal_id) : null)

// ---- one task ---------------------------------------------------------------------------------------------------------------
const asideOpen = ref(false)
const picked = ref<Task | null>(null)
function show(x: Task) {
  if (phone.value && picked.value?.id === x.id) return void (picked.value = null)
  picked.value = x
  asideOpen.value = true
}
const forDeal = ref<Deal | null>(null)
const forContact = ref<components['schemas']['CrmCustomer'] | null>(null)
watch(() => [route.query.task, route.query.deal, route.query.contact, allowed.value] as const, async ([task, deal, contact, ok]) => {
  if (!ok) return
  // what was asked last wins: a row pressed meanwhile, or another link, is not replaced by a late answer
  const before = picked.value
  const still = () => route.query.task === task && route.query.deal === deal && route.query.contact === contact
  try {
    if (text(task) && picked.value?.id !== text(task)) {
      const found = (await call(useApi().GET('/crm/tasks/{task}', { params: { ...inWorkspace(), path: { task: text(task)! } } }))).data
      if (found.deal_id && mayDeals.value) void deals.ask([found.deal_id])
      if (still() && picked.value === before) show(found)
    }
    if (text(deal)) {
      const found = (await call(useApi().GET('/crm/deals/{deal}', { params: { ...inWorkspace(), path: { deal: text(deal)! } } }))).data
      if (still()) forDeal.value = found
    } else if (text(contact)) {
      const c = (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact: text(contact)! } } }))).data
      if (still()) forContact.value = { id: c.id, name: c.name, phone: c.phone }
    }
  } catch (e) {
    toast.error(e instanceof ApiError && e.status === 404 ? t('crm.tasks.gone') : explain(e))
  }
}, { immediate: true })
watch(() => session.workspaceId, () => { picked.value = null; asideOpen.value = false; forDeal.value = forContact.value = null })
function unlink() {
  forDeal.value = forContact.value = null
  void setQuery({ deal: undefined, contact: undefined })
}
function changed(x: Task) {
  if (picked.value?.id === x.id) picked.value = x
  if (x.status !== status.value || (owner.value !== 'all' && x.owner_id !== (owner.value === 'me' ? session.user?.id : owner.value))) list.remove(x.id)
  else list.replace(x)
}
function added(x: Task) {
  if (forDeal.value || forContact.value) unlink()
  if (status.value === 'open' && (owner.value === 'all' || x.owner_id === (owner.value === 'me' ? session.user?.id : owner.value))) void list.reload(true)
}
/** The tasks being saved: a second click on one does nothing, and ticking five in a row works. */
const busy = ref<ReadonlySet<string>>(new Set())
async function setStatus(x: Task, to: 'open' | 'done' | 'cancelled') {
  if (busy.value.has(x.id)) return
  busy.value = new Set([...busy.value, x.id])
  try {
    const data = (await call(useApi().PATCH('/crm/tasks/{task}', { params: { ...inWorkspace(), path: { task: x.id } }, body: { status: to } }))).data
    changed(data)
    if (picked.value?.id === x.id && to !== 'open') picked.value = null
    toast.success(t(`crm.tasks.became.${to}`), { action: { label: t('ui.undo'), onClick: () => void undo(data, x.status) } })
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = new Set([...busy.value].filter((id) => id !== x.id))
  }
}
async function undo(x: Task, to: Task['status']) {
  try {
    await call(useApi().PATCH('/crm/tasks/{task}', { params: { ...inWorkspace(), path: { task: x.id } }, body: { status: to } }))
    void list.reload(true)
  } catch (e) {
    toast.error(explain(e))
  }
}

const shows = computed<SideItem[]>(() => [
  { key: 'me', label: t('crm.tasks.mine'), icon: 'user', active: owner.value === 'me' },
  { key: 'all', label: t('crm.tasks.everyone'), icon: 'users', active: owner.value === 'all' },
  ...(owner.value !== 'me' && owner.value !== 'all' ? [{ key: owner.value, label: nameOf(owner.value) ?? t('crm.owner.gone'), icon: 'user' as const, active: true }] : []),
])
const countOf = (id: string) => (whole.value ? groups.value.find((g) => g.id === id)?.tasks.length ?? 0 : null)
const whens = computed<SideItem[]>(() => [
  { key: 'overdue', label: t('crm.tasks.group.overdue'), icon: 'alert', count: countOf('overdue'), tone: countOf('overdue') ? 'danger' : 'default', active: when.value === 'overdue' },
  { key: 'today', label: t('crm.tasks.group.today'), icon: 'clock', count: countOf('today'), active: when.value === 'today' },
  { key: 'week', label: t('crm.tasks.group.week'), icon: 'calendar', count: countOf('week'), active: when.value === 'week' },
])
const closed = computed<SideItem[]>(() => [
  { key: 'done', label: t('crm.tasks.status.done'), icon: 'check', active: status.value === 'done' },
  { key: 'cancelled', label: t('crm.tasks.status.cancelled'), icon: 'x', active: status.value === 'cancelled' },
])
const statuses = computed(() => (['open', 'done', 'cancelled'] as const).map((value) => ({ value, label: t(`crm.tasks.status.${value}`) })))
const ownerChips = computed(() => [{ id: 'me', label: t('crm.tasks.mine') }, { id: 'all', label: t('crm.tasks.everyone') }])
const ownerChip = computed({ get: () => owner.value, set: (v: string | string[] | undefined) => void setQuery({ owner: v === 'all' ? 'all' : undefined }) })
const pickWhen = (key: string) => void setQuery({ status: undefined, when: when.value === key ? undefined : key })
</script>

<template>
  <UiFrame v-model:aside-open="asideOpen" :side-label="t('customers.menu')" :aside-label="t('crm.tasks.task')">
    <template #side>
      <CustomersSide current="tasks">
        <UiSideGroup :title="t('crm.show')" :items="shows" collapsible @select="(k) => setQuery({ owner: k === 'me' ? undefined : k })" />
        <UiSideGroup :title="t('crm.tasks.when')" :items="whens" collapsible @select="pickWhen" />
        <UiSideGroup :title="t('crm.closed')" :items="closed" collapsible @select="(k) => (status = k)" />
        <div v-if="members.length > 1" class="mt-3.5 px-2"><OwnerSelect :model-value="owner === 'me' || owner === 'all' ? '' : owner" none :none-label="t('crm.segments.choose')" :label="t('crm.tasks.of')" @update:model-value="setQuery({ owner: $event && $event !== session.user?.id ? $event : undefined })" /></div>
      </CustomersSide>
    </template>
    <template #topbar>
      <h1 class="font-display text-h1 font-bold tracking-[-0.01em]">{{ t('crm.tasks.title') }}</h1>
      <span v-if="summary" class="text-caption text-muted">{{ summary }}</span>
      <UiSegmented v-if="!phone" v-model="status" class="ms-auto !self-center" size="sm" :label="t('crm.tasks.statusLabel')" :options="statuses" />
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('crm.tasks.denied')" :body="t('crm.denied')" />
    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <div v-else class="flex flex-col gap-3.5 py-4 md:px-gutter [&>*]:shrink-0">
      <template v-if="phone">
        <UiSegmented v-model="status" block class="mx-4 !w-auto sm:mx-5" :label="t('crm.tasks.statusLabel')" :options="statuses" />
        <UiFilterChips v-model="ownerChip" class="px-gutter" :label="t('crm.show')" :chips="ownerChips" />
      </template>
      <TaskAdd v-if="mayManage" class="mx-4 sm:mx-5 md:mx-0" :may-assign="mayAssign" :deal="forDeal" :contact="forContact" @added="added" @unlink="unlink" />
      <p v-if="when" class="max-md:px-gutter"><UiFilterChip :label="t(`crm.tasks.group.${when}`)" active clearable @click="setQuery({ when: undefined })" @clear="setQuery({ when: undefined })" /></p>

      <UiSkeletonRows v-if="loading" v-show="waiting" shape="list" :rows="6" />
      <UiErrorState v-else-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" support-to="/support" @retry="list.reload()" />
      <UiEmptyState v-else-if="!rows.length" class="mx-4 sm:mx-5 md:mx-0" :variant="when ? 'filtered' : status === 'open' ? 'done' : 'default'" icon="confirm" :title="t(`crm.tasks.empty.${when ? 'when' : status}`)" :body="t(`crm.tasks.empty.${status === 'open' ? 'openBody' : 'closedBody'}`)" />
      <template v-else>
        <section v-for="g in groups" :key="g.id" class="overflow-hidden border-line md:rounded-card md:border max-md:border-y" :aria-label="t(`crm.tasks.group.${g.id}`)">
          <h2 class="flex items-center gap-2 border-b border-line bg-surface-page px-3.5 py-2 font-semibold" :class="g.id === 'overdue' ? 'text-danger' : ''">{{ t(`crm.tasks.group.${g.id}`) }} <span v-if="!list.hasMore.value" class="text-caption font-normal text-muted tabular-nums">{{ num(g.tasks.length) }}</span></h2>
          <UiListMotion tag="div" :keys="g.tasks.map((x) => x.id)">
            <div v-for="x in g.tasks" :key="x.id" class="border-b border-line-soft last:border-0">
              <TaskRow :task="x" :current="picked?.id === x.id" :may-edit="mayEdit(x)" :busy="busy.has(x.id)" :now="now" :deal="dealOf(x)" :owner="nameOf(x.owner_id)" @open="show(x)" @tick="setStatus(x, x.status === 'open' ? 'done' : 'open')" />
              <!-- a phone: the task opens under its row (W15-M) -->
              <div v-if="phone && picked?.id === x.id" class="border-t border-line bg-surface-selected px-gutter py-3"><TaskEditor :task="picked" :may-edit="mayEdit(x)" :may-assign="mayAssign" :busy="busy.has(picked.id)" :deal="dealOf(picked)" @changed="changed" @status="setStatus(picked, $event)" /></div>
            </div>
          </UiListMotion>
        </section>
        <UiPagination class="max-md:px-gutter" :loaded="rows.length" :has-more="list.hasMore.value" :loading="list.loadingMore.value" @load-more="list.more" />
      </template>
      <!-- opened from a link, and not in the list on screen -->
      <section v-if="phone && picked && !loading && !rows.some((x) => x.id === picked?.id)" class="border-y border-line bg-surface-selected px-gutter py-3"><TaskEditor :task="picked" :may-edit="mayEdit(picked)" :may-assign="mayAssign" :busy="busy.has(picked.id)" :deal="dealOf(picked)" @changed="changed" @status="setStatus(picked, $event)" /></section>
    </div>

    <template v-if="picked && !phone" #aside>
      <UiEndPanel :title="t('crm.tasks.task')" @close="picked = null"><TaskEditor :task="picked" :may-edit="mayEdit(picked)" :may-assign="mayAssign" :busy="busy.has(picked.id)" :deal="dealOf(picked)" @changed="changed" @status="setStatus(picked, $event)" /></UiEndPanel>
    </template>
  </UiFrame>
</template>
