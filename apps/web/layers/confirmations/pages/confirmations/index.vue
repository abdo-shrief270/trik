<script setup lang="ts">
import { resendConfirmation, useOpsError } from '../../../orders/composables/useOrderOps'
import type { CancelReasonCode } from '../../../orders/utils/orders'
import type { BoardOrder } from '../../composables/useBoard'
import { useBoard, useGovernorates } from '../../composables/useBoard'
import { STAGES, activeFilters, eligibleFor, emptyFilters, isStage, type BoardFilters } from '../../utils/board'

// The confirmation board: stages · filters · orders with bulk actions. The stage lives in the URL (?stage=).
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const { can } = usePermissions()
// the agents' call queue (#193), where Trik turned it on
const { optIn } = useFeatures()
const callQueueOn = computed(() => optIn('call_queue'))
const governorates = useGovernorates()
useHead({ title: () => `${t('nav.confirmations')} · ${t('brand.name')}` })

const filters = ref<BoardFilters>(emptyFilters(isStage(route.query.stage) ? route.query.stage : 'new'))
watch(() => filters.value.stage, (stage) => router.replace({ query: { ...route.query, stage } }))
const board = useBoard(filters)

const stageGroups = computed(() => [{
  id: 'stages',
  label: t('board.queue'),
  items: STAGES.map((s) => ({ id: s, label: t(`board.stage.${s}`), count: board.counts.value[s] ?? 0, tone: s === 'needs_call' && (board.counts.value[s] ?? 0) > 0 ? ('danger' as const) : undefined })),
}])
const stage = computed({ get: () => filters.value.stage, set: (s: string) => isStage(s) && (filters.value = { ...filters.value, stage: s }) })
const filterCount = computed(() => activeFilters(filters.value))
function clearFilters() {
  filters.value = emptyFilters(filters.value.stage)
}
const minRisk = computed({ get: () => String(filters.value.minRisk), set: (v: string) => (filters.value.minRisk = Number(v) as BoardFilters['minRisk']) })

// From `2xl` the filter column carries the page title and the stages; below it the page does (title, stage chips, a filter sheet).
const desktop = useBreakpoint('2xl')
const filtersOpen = ref(false)
const stageChip = chipModel(stage)
const stageChips = computed(() => STAGES.map((s) => ({ id: s, label: t(`board.stage.${s}`), count: board.counts.value[s] ?? 0 })))

// Why the list is empty decides what it says: filters hide it, nothing has ever arrived, or the queue is done.
const emptyKind = computed<'filtered' | 'first-run' | 'done' | 'default'>(() => {
  if (filterCount.value) return 'filtered'
  if (STAGES.every((s) => !(board.counts.value[s] ?? 0))) return 'first-run'
  return ['new', 'awaiting_customer', 'needs_call'].includes(filters.value.stage) ? 'done' : 'default'
})

const canConfirm = computed(() => can('orders.orders.confirm'))
const canUpdate = computed(() => can('orders.orders.update'))
const busyRow = ref<string | null>(null)
const busyBulk = ref<'confirm' | 'cancel' | 'remind' | null>(null)
const drawer = ref<BoardOrder | null>(null)
const drawerBusy = ref<'confirm' | 'cancel' | 'resend' | null>(null)
const explainOps = useOpsError()

// A change was approved or rejected, or a shipment booked, in the drawer: show the order as it is now.
async function drawerChanged(o: BoardOrder) {
  void board.refresh()
  try {
    const res = await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: o.id } } }))
    if (res.data && drawer.value?.id === o.id) drawer.value = { ...drawer.value, ...res.data }
  } catch {
    // the board's own refresh shows it
  }
}
// The same when it changes elsewhere (the customer wrote what to change, a teammate decided it).
onRealtime((e) => e.type === 'change_request.updated' && drawer.value?.id === e.order_id && void drawerChanged(drawer.value))

// "Resend confirmation" (#105): the confirmation message again, now.
async function resendOne(o: BoardOrder) {
  if (drawerBusy.value) return
  drawerBusy.value = 'resend'
  try {
    const result = await resendConfirmation(o.id)
    if (result === 'sent') toast.success(t('ops.next.resent', { n: orderNo(o.number) }))
    else if (result === 'skipped') toast.info(t('ops.next.resendSkipped'))
    else toast.error(explainOps(new ApiError({ status: 409, code: result.code })))
  } catch (e) {
    toast.error(explainOps(e))
  } finally {
    drawerBusy.value = null
  }
}

function explain(e: unknown) {
  if (!(e instanceof ApiError)) return t('errors.generic')
  const k = `inbox.errors.${e.code}`
  return t(k) !== k ? t(k) : t(problemMessageKey(e.problem))
}

async function confirmOne(o: BoardOrder, fromDrawer = false) {
  if (fromDrawer) drawerBusy.value = 'confirm'
  else busyRow.value = o.id
  // The row leaves at once: keep the keyboard on the order that takes its place.
  const at = board.rows.value.findIndex((x) => x.id === o.id)
  const hadFocus = !fromDrawer && focusedId() === o.id
  try {
    const done = board.single(o, 'confirm')
    if (hadFocus) void nextTick(() => focusRow(indexAfterRemoval(at, board.rows.value.length)))
    await done
    toast.success(t('order.confirmedDone', { n: orderNo(o.number) }))
    if (fromDrawer) drawer.value = null
  } catch (e) {
    toast.error(explain(e))
    // The failed confirm put the row back: give the keyboard back to it (focus had moved on to its neighbour).
    if (hadFocus) void nextTick(() => {
      const row = rowOf(o.id)
      if (row) {
        row.querySelector<HTMLElement>('button, a')?.focus()
        row.scrollIntoView({ block: 'nearest' })
      }
    })
  } finally {
    busyRow.value = null
    drawerBusy.value = null
  }
}

async function runBulk(action: 'confirm' | 'cancel' | 'remind', reason?: string, code?: CancelReasonCode) {
  busyBulk.value = action
  try {
    const s = await board.bulk(action, reason, code)
    if (!s) return
    const lines = [t(`board.bulk.done.${action}`, { n: s.done })]
    if (s.skipped) lines.push(t('board.bulk.skipped', { n: s.skipped }))
    for (const [code, n] of Object.entries(s.errors)) lines.push(t('board.bulk.failed', { n, reason: t(`inbox.errors.${code}`, code) }))
    if (s.notFound) lines.push(t('board.bulk.gone', { n: s.notFound }))
    if (Object.keys(s.errors).length) toast.error(lines.join(' · '))
    else toast.success(lines.join(' · '))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busyBulk.value = null
  }
}

// Cancel (one or many) asks first, with an optional reason.
const cancelTarget = ref<'bulk' | BoardOrder | null>(null)
const cancelReason = ref('')
const cancelCode = ref<CancelReasonCode | ''>('')
const cancelOpen = computed({ get: () => !!cancelTarget.value, set: (v) => { if (!v) cancelTarget.value = null } })
async function doCancel() {
  const target = cancelTarget.value
  const reason = cancelReason.value.trim() || undefined
  const code = cancelCode.value || undefined
  cancelTarget.value = null
  cancelReason.value = ''
  cancelCode.value = ''
  if (target === 'bulk') return runBulk('cancel', reason, code)
  if (!target) return
  drawerBusy.value = 'cancel'
  try {
    await board.single(target, 'cancel', reason, code)
    toast.success(t('order.cancelledDone', { n: orderNo(target.number) }))
    drawer.value = null
  } catch (e) {
    toast.error(explain(e))
  } finally {
    drawerBusy.value = null
  }
}

// Keyboard: J / K move between orders (focus goes to the order's number, so Enter opens it), C confirms, X ticks,
// / goes to the filters. Listed in the shortcuts sheet (`?`).
const list = ref<HTMLElement | null>(null)
const rowOf = (id: string) => list.value?.querySelector<HTMLElement>(`[data-row-key="${CSS.escape(id)}"]`) ?? null
const focusedId = () => (document.activeElement as HTMLElement | null)?.closest<HTMLElement>('[data-row-key]')?.dataset.rowKey ?? null
const focused = () => board.rows.value.find((o) => o.id === focusedId()) ?? null
function focusRow(index: number) {
  const o = board.rows.value[index]
  const row = o && rowOf(o.id)
  if (!row) return false
  row.querySelector<HTMLElement>('button, a')?.focus()
  row.scrollIntoView({ block: 'nearest' })
}
const move = (delta: 1 | -1) => focusRow(moveIndex(board.rows.value.findIndex((o) => o.id === focusedId()), board.rows.value.length, delta))
useShortcuts({
  j: () => move(1),
  k: () => move(-1),
  o: () => (focused() ? (drawer.value = focused()) : false),
  enter: () => (focused() ? (drawer.value = focused()) : false),
  c: () => {
    const o = focused()
    if (!o || !canConfirm.value || busyRow.value || o.next_action === 'fix_address' || !eligibleFor('confirm', filters.value.stage) || filters.value.stage === 'confirmed') return false
    void confirmOne(o)
  },
  x: () => {
    const o = focused()
    if (!o || !canConfirm.value) return false
    board.toggle(o.id)
  },
  '/': () => {
    if (!desktop.value) return void (filtersOpen.value = true)
    document.querySelector<HTMLElement>('#board-filters select, #board-filters input')?.focus()
  },
})
</script>

<template>
  <div class="flex min-h-0 flex-1">
    <AppFilterPanel v-model="stage" v-model:open="filtersOpen" heading-tag="h1" from="2xl" :title="t('nav.confirmations')" :groups="stageGroups" :count="filterCount" @clear="clearFilters">
      <section id="board-filters" class="mt-6 space-y-4 border-t border-line px-2 pt-5" :aria-label="t('board.filters')">
        <div class="flex min-h-6 items-center justify-between">
          <h3 class="text-sm font-semibold text-muted">{{ t('board.filters') }}</h3>
          <button v-if="filterCount" type="button" class="relative text-sm font-semibold text-indigo hit-44 hover:underline max-2xl:hidden" @click="clearFilters">{{ t('board.clear', { n: filterCount }) }}</button>
        </div>
        <UiSelect v-model="filters.owner" :label="t('board.owner')" :options="[{ value: '', label: t('board.ownerAll') }, { value: 'me', label: t('board.ownerMe') }, { value: 'unassigned', label: t('board.ownerNone') }]" />
        <UiSelect v-model="filters.governorate" :label="t('board.governorate')" :options="[{ value: '', label: t('board.anyGovernorate') }, ...governorates.options.value]" />
        <div>
          <p class="mb-1.5 text-sm font-semibold" aria-hidden="true">{{ t('board.minRisk') }}</p>
          <UiSegmented v-model="minRisk" block size="sm" :label="t('board.minRisk')" :options="[{ value: '0', label: t('board.any') }, { value: '40', label: '40+' }, { value: '60', label: '60+' }]" />
        </div>
        <div class="grid grid-cols-2 gap-2">
          <UiInput v-model="filters.minTotal" :label="t('board.minTotal')" inputmode="decimal" dir="ltr" />
          <UiInput v-model="filters.maxTotal" :label="t('board.maxTotal')" inputmode="decimal" dir="ltr" />
        </div>
        <div class="grid gap-2">
          <UiDateField v-model="filters.from" :label="t('board.from')" :max="filters.to || undefined" />
          <UiDateField v-model="filters.to" :label="t('board.to')" :min="filters.from || undefined" />
        </div>
      </section>
    </AppFilterPanel>

    <section class="flex min-w-0 flex-1 flex-col px-gutter pt-5 pb-6 lg:pt-6" :aria-label="t(`board.stage.${filters.stage}`)">
      <AppListHeader :title="desktop ? t(`board.stage.${filters.stage}`) : t('nav.confirmations')" :tag="desktop ? 'h2' : 'h1'" :help-href="helpUrl('confirmation-board', locale)">
        <template #badge>
          <UiBadge v-if="desktop" :count="board.counts.value[filters.stage] ?? 0" :max="9999" />
          <UiHelp :title="t(`board.stage.${filters.stage}`)" :text="t(`help.stage.${filters.stage}`)" :href="helpUrl('board-stages', locale)" />
        </template>
        <template #actions>
          <AppFilterButton from="2xl" :count="filterCount" @click="filtersOpen = true" />
          <UiButton v-if="callQueueOn && can('confirmation.calls.work')" to="/confirmations/calls" variant="secondary" size="sm"><UiIcon name="phone" :size="16" />{{ t('calls.title') }}</UiButton>
          <UiButton to="/confirmations/settings" variant="secondary" size="sm"><UiIcon name="rules" :size="16" />{{ t('board.rules') }}</UiButton>
        </template>
        <UiFilterChips v-if="!desktop" v-model="stageChip" :label="t('board.queue')" :chips="stageChips" />
      </AppListHeader>

      <!-- Bulk actions: stays in view while the list scrolls -->
      <Transition enter-active-class="transition duration-base" enter-from-class="opacity-0 -translate-y-2">
        <div v-if="board.selected.value.size && canConfirm" class="z-sticky mb-3 flex flex-wrap items-center gap-2 rounded-card border border-indigo/20 bg-indigo-soft px-4 py-3 max-md:sticky max-md:top-2 max-md:shadow-1" role="region" :aria-label="t('board.bulk.label')">
          <span class="me-2 font-semibold text-indigo-strong">{{ t('board.bulk.selected', { n: board.selected.value.size }) }}</span>
          <UiButton v-if="eligibleFor('confirm', filters.stage)" size="sm" :loading="busyBulk === 'confirm'" :disabled="!!busyBulk" @click="runBulk('confirm')"><UiIcon name="check" :size="16" />{{ t('board.confirm') }}</UiButton>
          <UiButton v-if="eligibleFor('remind', filters.stage)" size="sm" variant="secondary" :loading="busyBulk === 'remind'" :disabled="!!busyBulk" @click="runBulk('remind')">{{ t('board.bulk.remind') }}</UiButton>
          <UiButton v-if="eligibleFor('cancel', filters.stage)" size="sm" variant="secondary" class="!text-danger" :disabled="!!busyBulk" @click="cancelTarget = 'bulk'">{{ t('board.bulk.cancel') }}</UiButton>
          <span class="flex-1" />
          <button v-if="!board.allSelected.value" type="button" class="relative text-sm font-semibold text-indigo-strong hit-44 hover:underline" @click="board.toggleAll()">{{ t(board.hasMore.value ? 'board.bulk.allLoaded' : 'board.bulk.all', { n: board.rows.value.length }) }}</button>
          <button type="button" class="relative text-sm font-semibold text-muted hit-44 hover:text-ink" @click="board.selected.value = new Set()">{{ t('board.bulk.clear') }}</button>
        </div>
      </Transition>

      <div ref="list" class="contents">
      <BoardTable
        :rows="board.rows.value"
        :stage="filters.stage"
        :selected="board.selected.value"
        :can-confirm="canConfirm"
        :can-update="canUpdate"
        :busy="busyRow"
        :governorate="governorates.nameOf"
        :loading="board.loading.value && !board.rows.value.length"
        :failed="!!board.error.value"
        :has-more="board.hasMore.value"
        :loading-more="board.loading.value && board.rows.value.length > 0"
        @update:selected="board.selected.value = $event"
        @open="drawer = $event"
        @confirm="confirmOne($event)"
        @load-more="board.loadMore()"
      >
        <template #error>
          <UiErrorState :message="explain(board.error.value)" :request-id="board.error.value?.problem.requestId" :retrying="board.loading.value" support-to="/support" @retry="board.reload()" />
        </template>
        <template #empty>
          <UiEmptyState v-if="emptyKind === 'filtered'" variant="filtered" :title="t('board.emptyFiltered')" :body="t('board.emptyFilteredBody')">
            <UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('board.clear', { n: filterCount }) }}</UiButton>
          </UiEmptyState>
          <UiEmptyState
            v-else-if="emptyKind === 'first-run'"
            variant="first-run"
            icon="orders"
            :title="t('board.firstRun.title')"
            :body="t('board.firstRun.body')"
            :steps="[t('board.firstRun.step1'), t('board.firstRun.step2'), t('board.firstRun.step3')]"
            :learn-more-href="helpUrl('confirmation-board', locale)"
            :learn-more-label="t('board.firstRun.guide')"
          >
            <SetupHint :needs="['whatsapp', 'template', 'store', 'confirmation']">
              <UiButton v-if="can('commerce.stores.manage')" to="/settings/stores" size="sm">{{ t('board.firstRun.connect') }}</UiButton>
            </SetupHint>
            <UiButton v-if="can('orders.orders.create')" to="/orders/new" variant="secondary" size="sm"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else :variant="emptyKind" :icon="emptyKind === 'done' ? 'checkCircle' : 'orders'" :title="t(`board.empty.${filters.stage}.title`)" :body="t(`board.empty.${filters.stage}.body`)" />
        </template>
      </BoardTable>
      </div>
    </section>

    <OrderDrawer :order="drawer" :can-confirm="canConfirm" :can-update="canUpdate" :can-reply="can('inbox.conversations.reply')" :can-book="can('couriers.shipments.create')" :busy="drawerBusy" @close="drawer = null" @confirm="confirmOne($event, true)" @cancel="cancelTarget = $event" @resend="resendOne" @changed="drawerChanged" />

    <UiModal v-model="cancelOpen" size="sm" :title="cancelTarget === 'bulk' ? t('board.bulk.cancelTitle', { n: board.selected.value.size }) : t('order.cancelTitle', { n: orderNo((cancelTarget as BoardOrder | null)?.number) })">
      <p class="text-body leading-relaxed text-muted">{{ t('order.cancelBody') }}</p>
      <div class="mt-4"><CancelReasonSelect v-model="cancelCode" /></div>
      <div class="mt-3"><UiInput v-model="cancelReason" :label="t('board.reason')" :hint="t('board.reasonHint')" /></div>
      <template #footer>
        <UiButton variant="secondary" @click="cancelTarget = null">{{ t('order.keep') }}</UiButton>
        <UiButton variant="danger" @click="doCancel">{{ t('order.cancelYes') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
