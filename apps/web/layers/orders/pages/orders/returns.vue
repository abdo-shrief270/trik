<script setup lang="ts">
import type { components } from '~/types/api'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { RESCUE_VIEWS, RETURN_VIEWS, closesSoon, isReturnView, rescueAction, returnActions, returnTone, type RescueView, type ReturnView } from '../../utils/returns'

/**
 * Delivery and returns (W9): parcels the courier could not deliver and Trik could not fix in the chat (#196), then
 * the returns and exchanges customers asked for (#197), with the open one in the end panel (?r=). Behind the
 * `couriers` feature. The API filters each list by one status, and a return carries only its order's id: the order's
 * number and customer are read one by one for the rows on screen.
 */
type Rescue = components['schemas']['DeliveryRescue'] & { order_id: string; order_number?: string | null; customer_name?: string | null }
type Return = components['schemas']['ReturnRequest']

const { t, te, locale } = useI18n()
const when = useWhen()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view, pending: featuresPending } = useFeatures()
useHead({ title: () => `${t('returns.title')} · ${t('brand.name')}` })
const on = computed(() => permsLoaded.value && view('couriers') === 'on' && can('orders.orders.view'))
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const desk = useMediaQuery(FRAME_QUERY.desk)
const phone = computed(() => !tablet.value)
const tab = ref<'rescue' | 'returns'>('rescue') // the phone shows one of the two lists at a time

// ---- delivery rescue ----
const RESCUE_STATUSES: Record<RescueView, readonly NonNullable<Rescue['status']>[]> = { needs_agent: ['needs_agent'], waiting: ['scheduled', 'sent', 'awaiting_address'], rescued: ['rescheduled', 'address_updated'] }
const rescueTab = ref<RescueView>('needs_agent')
const rescues = useStatusPages<Rescue>(() => ({ statuses: RESCUE_STATUSES[rescueTab.value], on: on.value }), (status, cursor) =>
  call(useApi().GET('/couriers/rescues', { params: { ...inWorkspace(), query: { status: status as 'needs_agent', per_page: 20, ...(cursor ? { cursor } : {}) } } })) as Promise<{ data?: Rescue[]; meta?: { next_cursor?: string | null } }>)
// Known only for the list on screen, and only when all of it is loaded: a count is never a part of the truth.
const settled = useSettledRescues()
const rescueRows = computed(() => rescues.rows.value.filter((r) => r.status !== 'needs_agent' || !settled.value[r.id]))
const rescueCount = computed(() => (rescues.loaded.value && !rescues.error.value && !rescues.hasMore.value ? rescueRows.value.length : null))
const acting = ref<Rescue | null>(null)
const rescueTitle = ref<HTMLElement | null>(null)
/** The row (and its button) leaves with the action: the keyboard goes to the list's title, not to the top of the page. */
function rescued() {
  void rescues.reload(true)
  setTimeout(() => { if (!document.activeElement || document.activeElement === document.body) rescueTitle.value?.focus() }, 300)
}

// ---- returns and exchanges ----
const status = computed({
  get: (): ReturnView => (isReturnView(route.query.status) ? route.query.status : 'all'),
  set: (s: ReturnView) => void router.replace({ query: { ...route.query, status: s === 'all' ? undefined : s, r: undefined } }),
})
const returns = useStatusPages<Return>(() => ({ statuses: [status.value], on: on.value }), (s, cursor) =>
  call(useApi().GET('/returns', { params: { ...inWorkspace(), query: { per_page: 20, ...(s === 'all' ? {} : { status: s as NonNullable<Return['status']> }), ...(cursor ? { cursor } : {}) } } })))
const returnCount = computed(() => (returns.loaded.value && !returns.error.value && !returns.hasMore.value ? returns.rows.value.length : null))

// ---- the open return (?r=): from the list, or read on its own when the list does not hold it ----
const asideOpen = ref(false)
const single = ref<Return | null>(null)
const pickedId = computed(() => (typeof route.query.r === 'string' ? route.query.r : null))
const picked = computed<Return | null>(() => (pickedId.value ? returns.rows.value.find((r) => r.id === pickedId.value) ?? (single.value?.id === pickedId.value ? single.value : null) : null))
const orders = useOrdersById(() => [...new Set([...returns.rows.value.map((r) => r.order_id), ...(picked.value ? [picked.value.order_id] : [])])])
async function readPicked(id: string | null) {
  if (!id || !on.value) return
  try {
    const res = await call(useApi().GET('/returns/{return}', { params: { ...inWorkspace(), path: { return: id } } }))
    if (pickedId.value === id) single.value = res.data ?? null
  } catch {
    if (pickedId.value === id) show(null) // gone, or another workspace's
  }
}
watch([pickedId, on], ([id, ready]) => { if (id && ready) { asideOpen.value = true; tab.value = 'returns'; if (!picked.value) void readPicked(id) } }, { immediate: true, flush: 'post' })
function show(r: Return | null) {
  void router.replace({ query: { ...route.query, r: r?.id } })
  asideOpen.value = !!r
}
watch(asideOpen, (is) => { if (!is && pickedId.value && !desk.value) show(null) })
function changed(r: Return | null) {
  if (r) single.value = r
  else void readPicked(pickedId.value)
  void returns.reload(true)
}

const soon = settle(() => { void returns.reload(true); if (pickedId.value) void readPicked(pickedId.value) }, 800)
const soonRescues = settle(() => void rescues.reload(true), 1500)
onRealtime((e) => {
  if (!on.value) return
  if (e.type === 'return.updated' || e.type === 'resync') soon()
  if (e.type === 'order.updated' || e.type === 'resync') soonRescues()
})

// ---- the side panel, and the phone's two tabs ----
const sideOpen = ref(false)
const rescueItems = computed<SideItem[]>(() => RESCUE_VIEWS.map((v) => ({ key: v, label: t(`returns.rescue.view.${v}`), icon: ({ needs_agent: 'alert', waiting: 'clock', rescued: 'check' } as const)[v], count: v === rescueTab.value ? rescueCount.value : null, tone: v === 'needs_agent' && rescueCount.value ? 'danger' : 'default', active: v === rescueTab.value })))
const returnItems = computed<SideItem[]>(() => RETURN_VIEWS.map((v) => ({ key: v, label: t(`returns.view.${v}`), icon: v === 'all' ? 'undo' as const : undefined, count: v === status.value ? returnCount.value : null, active: v === status.value })))
const setRescue = (k: string) => { rescueTab.value = k as RescueView; tab.value = 'rescue'; sideOpen.value = false }
const setReturns = (k: string) => { status.value = k as ReturnView; tab.value = 'returns'; sideOpen.value = false }
const rescueChip = chipModel(computed({ get: () => rescueTab.value as string, set: setRescue }))
const returnChip = chipModel(computed({ get: () => status.value as string, set: setReturns }))
const recording = ref(false)

const canShip = computed(() => can('couriers.shipments.create'))
const rescueColumns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('returns.rescue.col.order'), primary: true },
  { id: 'customer', label: t('returns.rescue.col.customer') },
  { id: 'what', label: t('returns.rescue.col.what') },
  { id: 'answer', label: t('returns.rescue.col.answer') },
  { id: 'closes', label: t('returns.rescue.col.closes'), class: 'whitespace-nowrap' },
  { id: 'action', label: t('returns.col.action'), hideLabel: true, align: 'end' },
])
const returnColumns = computed<TableColumn[]>(() => [
  { id: 'order', label: t('returns.col.order'), primary: true },
  { id: 'customer', label: t('returns.col.customer') },
  { id: 'kind', label: t('returns.col.kind') },
  { id: 'reason', label: t('returns.col.reason') },
  { id: 'status', label: t('returns.col.status') },
  { id: 'asked', label: t('returns.col.asked'), class: 'whitespace-nowrap' },
  { id: 'action', label: t('returns.col.action'), hideLabel: true, align: 'end' },
])
function why(r: Rescue): string {
  if (r.courier_result === 'courier-unsupported') return t('returns.rescue.courier.unsupported')
  if (r.courier_result === 'courier-unavailable') return t('returns.rescue.courier.unavailable')
  return r.reason && te(`returns.rescue.why.${r.reason}`) ? t(`returns.rescue.why.${r.reason}`) : ''
}
function answer(r: Rescue): string {
  if (r.answer === 'date') return r.chosen_date ? t('returns.rescue.answer.date', { date: formatDate(r.chosen_date, locale.value, 'short', 'UTC') }) : t('returns.rescue.answer.dateOnly')
  return t(r.answer === 'address' ? 'returns.rescue.answer.address' : 'returns.rescue.answer.none')
}
const items = (r: Return) => (r.items ?? []).map((i) => `${i.title} ×${i.quantity ?? 1}`).join(locale.value === 'ar' ? '، ' : ', ')
const errorText = (e: ApiError | null) => (e ? t(problemMessageKey(e.problem)) : '')
watch(() => session.workspaceId, () => { acting.value = null; single.value = null; if (pickedId.value) show(null) })
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" :title="t('returns.title')" :side-label="t('board.filters')" :aside-label="t('returns.panel.loading')">
    <template #side>
      <UiSideGroup :title="t('returns.rescue.title')" :items="rescueItems" collapsible @select="setRescue" />
      <UiSideGroup :title="t('returns.tabs.returns')" :items="returnItems" collapsible @select="setReturns" />
      <UiSideGroup
        :title="t('board.also')"
        :items="[
          { key: 'orders', label: t('nav.orders'), icon: 'orders', to: '/orders' },
          ...(can('couriers.settings.view') ? [{ key: 'settings', label: t('returns.settings'), icon: 'sliders' as const, to: '/settings/shipping' }] : []),
        ]"
      />
    </template>
    <template #topbar>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('returns.title')" :text="t('returns.help')" :href="helpUrl('shipping-updates', locale)" />
        <UiButton v-if="on && can('couriers.returns.request')" size="sm" variant="secondary" @click="recording = true"><UiIcon name="plus" :size="14" />{{ t('returns.record.button') }}</UiButton>
      </div>
    </template>

    <div v-if="!permsLoaded || featuresPending" class="p-gutter"><UiSkeletonRows shape="table" :rows="6" /></div>
    <UiProblemState v-else-if="view('couriers') !== 'on'" :kind="({ locked: 'locked', coming_soon: 'soon' } as const)[view('couriers') as 'locked'] ?? 'feature-off'" centered class="m-gutter" :title="t('returns.off.title')" :body="t('returns.off.body')"><UiButton to="/orders" size="sm" variant="secondary">{{ t('orders.back') }}</UiButton></UiProblemState>
    <UiProblemState v-else-if="!on" kind="permission" centered class="m-gutter" :title="t('board.denied.title')" :body="t('board.denied.body')" />

    <div v-else class="flex flex-col gap-4 px-gutter py-4">
      <UiSegmented v-if="phone" v-model="tab" block :label="t('returns.title')" :options="[{ value: 'rescue', label: t('returns.tabs.rescue') }, { value: 'returns', label: t('returns.tabs.returns') }]" />

      <!-- Delivery rescue -->
      <section v-if="!phone || tab === 'rescue'" class="min-w-0" aria-labelledby="rescue-title">
        <div class="mb-2 flex flex-wrap items-baseline gap-x-2"><h2 id="rescue-title" ref="rescueTitle" tabindex="-1" class="text-title font-semibold outline-none">{{ t('returns.rescue.title') }}</h2><p class="text-caption text-muted">{{ phone ? t('returns.rescue.sub') : t(`returns.rescue.view.${rescueTab}`) }}</p></div>
        <UiFilterChips v-if="phone" v-model="rescueChip" class="mb-3" :label="t('returns.rescue.title')" :chips="RESCUE_VIEWS.map((v) => ({ id: v, label: t(`returns.rescue.view.${v}`), count: v === rescueTab ? rescueCount ?? undefined : undefined }))" />
        <UiTable
          :caption="t('returns.rescue.title')" :columns="rescueColumns" :rows="rescueRows" stack :stack-below="720" :skeleton-rows="3"
          :row-label="(r) => t('board.rowLabel', { n: orderNo(r.order_number ?? '') })"
          :loading="rescues.loading.value && !rescueRows.length" :error="!!rescues.error.value && !rescues.rows.value.length"
          :loaded="rescueRows.length" :has-more="rescues.hasMore.value" :loading-more="rescues.loading.value && rescues.rows.value.length > 0" @load-more="rescues.more()"
        >
          <template #cell-order="{ row: r }">
            <NuxtLink :to="`/orders/${r.order_id}`" class="relative font-semibold text-indigo hit-44 hover:underline"><bdi dir="ltr">#{{ orderNo(r.order_number ?? '') }}</bdi></NuxtLink>
            <span class="text-caption font-normal text-muted stacked:ms-2 unstacked:block">{{ t('returns.rescue.attempt', { n: r.attempt }) }}</span>
          </template>
          <template #cell-customer="{ row: r }"><bdi class="font-medium">{{ r.customer_name || '—' }}</bdi></template>
          <template #cell-what="{ row: r }"><span>{{ t(`returns.rescue.status.${r.status}`) }}</span><span v-if="why(r)" class="block text-caption text-muted">{{ why(r) }}</span></template>
          <template #cell-answer="{ row: r }"><span :class="r.answer ? '' : 'text-muted'">{{ answer(r) }}</span><span v-if="r.answered_at" class="block text-caption text-muted">{{ when(r.answered_at) }}</span></template>
          <template #cell-closes="{ row: r }"><UiChip v-if="r.expires_at && rescueTab !== 'rescued'" :tone="closesSoon(r.expires_at) ? 'bad' : 'warn'">{{ when(r.expires_at) }}</UiChip><span v-else class="text-muted">—</span></template>
          <template #cell-action="{ row: r }">
            <UiButton v-if="rescueAction(r) && canShip" size="sm" variant="secondary" class="stacked:w-full" @click="acting = r">{{ t(rescueAction(r) === 'fix_address' ? 'returns.rescue.fixAddress' : 'returns.rescue.reschedule') }}</UiButton>
            <UiButton v-else size="sm" variant="secondary" class="stacked:w-full" :to="`/orders/${r.order_id}`">{{ t('returns.rescue.openOrder') }}</UiButton>
          </template>
          <template #error><UiErrorState compact :message="errorText(rescues.error.value)" :request-id="rescues.error.value?.problem.requestId" support-to="/support" @retry="rescues.reload()" /></template>
          <template #empty><UiEmptyState compact :variant="rescueTab === 'rescued' ? 'default' : 'done'" :icon="rescueTab === 'rescued' ? 'truck' : undefined" :title="t(`returns.rescue.empty.${rescueTab}`)" :body="t('returns.rescue.emptyBody')" /></template>
        </UiTable>
      </section>

      <!-- Returns and exchanges -->
      <section v-if="!phone || tab === 'returns'" class="min-w-0" aria-labelledby="returns-title">
        <div class="mb-2 flex flex-wrap items-baseline gap-x-2"><h2 id="returns-title" class="text-title font-semibold">{{ t('returns.list.title') }}</h2><p v-if="!phone" class="text-caption text-muted">{{ t(`returns.view.${status}`) }}</p></div>
        <UiFilterChips v-if="phone" v-model="returnChip" class="mb-3" :label="t('returns.tabs.returns')" :chips="RETURN_VIEWS.map((v) => ({ id: v, label: t(`returns.view.${v}`), count: v === status ? returnCount ?? undefined : undefined }))" />
        <UiTable
          :caption="t('returns.list.title')" :columns="returnColumns" :rows="returns.rows.value" stack :stack-below="720" clickable :current="pickedId"
          :row-label="(r) => t('board.rowLabel', { n: orderNo(orders.get(r.order_id)?.number ?? '') })"
          :loading="returns.loading.value && !returns.rows.value.length" :error="!!returns.error.value && !returns.rows.value.length"
          :loaded="returns.rows.value.length" :has-more="returns.hasMore.value" :loading-more="returns.loading.value && returns.rows.value.length > 0" @row-click="show" @load-more="returns.more()"
        >
          <template #cell-order="{ row: r }">
            <UiSkeleton v-if="orders.get(r.order_id) === undefined" class="h-4 w-14" />
            <button v-else type="button" class="relative font-semibold text-indigo hit-44 hover:underline" :aria-label="t('returns.open', { n: orderNo(orders.get(r.order_id)?.number ?? '') })" @click.stop="show(r)"><bdi dir="ltr">#{{ orderNo(orders.get(r.order_id)?.number ?? '') || '—' }}</bdi></button>
          </template>
          <template #cell-customer="{ row: r }"><UiSkeleton v-if="orders.get(r.order_id) === undefined" class="h-4 w-24" /><span v-else class="block font-medium"><bdi class="inline-block max-w-44 truncate align-bottom">{{ orders.get(r.order_id)?.customer?.name || formatPhone(orders.get(r.order_id)?.customer?.phone) || '—' }}</bdi></span></template>
          <template #cell-kind="{ row: r }"><UiChip :tone="r.kind === 'exchange' ? 'info' : 'mute'">{{ t(`returns.kind.${r.kind}`) }}</UiChip></template>
          <template #cell-reason="{ row: r }"><span>{{ t(`returns.reason.${r.reason_code}`) }}</span><span class="block text-caption text-muted"><bdi class="inline-block max-w-56 truncate align-bottom">{{ items(r) }}</bdi></span></template>
          <template #cell-status="{ row: r }"><UiChip :tone="returnTone(r.status)">{{ t(`returns.status.${r.status}`) }}</UiChip></template>
          <template #cell-asked="{ row: r }"><span class="text-muted">{{ relativeTime(r.created_at ?? '', locale) }}</span></template>
          <template #cell-action="{ row: r }"><UiButton v-if="can('couriers.returns.manage') && returnActions(r.status).length" size="sm" variant="secondary" class="stacked:w-full" @click.stop="show(r)">{{ t(r.status === 'requested' ? 'returns.review' : `returns.act.${returnActions(r.status)[0]}`) }}</UiButton></template>
          <template #error><UiErrorState compact :message="errorText(returns.error.value)" :request-id="returns.error.value?.problem.requestId" support-to="/support" @retry="returns.reload()" /></template>
          <template #empty>
            <UiEmptyState compact :variant="status === 'all' ? 'default' : 'filtered'" icon="undo" :title="t('returns.empty')" :body="t('returns.emptyBody')"><UiButton v-if="status !== 'all'" size="sm" variant="secondary" @click="status = 'all'">{{ t('returns.showAll') }}</UiButton></UiEmptyState>
          </template>
        </UiTable>
      </section>

      <RescueDialog :rescue="acting" @close="acting = null" @done="rescued" />
      <ReturnRecordDialog v-model="recording" @recorded="(r) => { returns.reload(true); if (r) show(r) }" />
    </div>

    <template v-if="picked && on" #aside>
      <ReturnPanel :item="picked" :order="orders.get(picked.order_id)" :can-manage="can('couriers.returns.manage')" @close="show(null)" @changed="changed" />
    </template>
  </UiFrame>
</template>
