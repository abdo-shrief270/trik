<script setup lang="ts">
import { riskLevel } from '../../../inbox/utils/inbox'
import type { CancelReasonCode } from '../../utils/orders'
import type { components } from '~/types/api'
import { hasLabel, paymentKind } from '../../utils/orders'
import { resendConfirmation, useOpsError } from '../../composables/useOrderOps'
import { canResendConfirmation, needsDecision, nextStep } from '../../utils/ops'

type Order = components['schemas']['Order']

/**
 * One order (W6): what was ordered and what to collect, everything that happened, the address and the courier, the
 * customer, the risk and the money. Confirming plays the signature on the status chip; nothing leaves the page.
 * From 1024 px two columns; on a phone one column in the order of the phone drawing, the main action pinned below.
 */
const { t, locale } = useI18n()
const riskLine = useRiskBands()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const id = computed(() => String(route.params.id))

const { data: order, status, error, refresh } = useAsyncData(
  () => `order:${id.value}`,
  async () => (await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: id.value } } }))).data ?? null,
  { watch: [id, () => session.workspaceId] },
)
useHead({ title: () => `${order.value ? `#${orderNo(order.value.number)}` : t('nav.orders')} · ${t('brand.name')}` })

const { data: members } = useAsyncData(
  () => `members:${session.workspaceId}`,
  async () => {
    try {
      return (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { default: () => [] },
)

// 404 (wrong id, or another workspace's order) reads as "not found"; anything else says what went wrong.
const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError && e.problem.status !== 404 ? t(problemMessageKey(e.problem)) : ''
})
const loadRequestId = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e.problem.requestId : undefined
})
const when = useWhen()
const placedAt = computed(() => when(order.value?.placed_at, true))
const canUpdate = computed(() => can('orders.orders.update'))
const canConfirm = computed(() => can('orders.orders.confirm'))
const isOpen = computed(() => !!order.value && ['new', 'confirming', 'awaiting_deposit'].includes(order.value.status))
const activityKey = ref(0)

const explain = useOpsError()
const step = computed(() => nextStep(order.value))

// The order changes elsewhere too (the customer answers, the courier reports, a teammate decides): refetch it.
const again = () => refreshQuietly([`order:${id.value}`])
const soon = settle(() => again().then(() => activityKey.value++).catch(() => {}))
onRealtime((e) => ((e.type === 'order.updated' && e.id === id.value) || (e.type === 'change_request.updated' && e.order_id === id.value) || e.type === 'resync') && soon())
async function opsChanged() {
  await refresh()
  activityKey.value++
}
// What has no event with this order's id (its deposit, a payment, the courier's news): the area says that some order moved. The
// parts beside the order are read again only when this one did.
useLive('orders', async () => {
  const before = JSON.stringify(order.value)
  await again()
  if (JSON.stringify(order.value) !== before) activityKey.value++
}, { gap: 4_000 })

// "Resend confirmation" (#105): the confirmation message again, now.
const resending = ref(false)
async function resend() {
  if (!order.value || resending.value) return
  resending.value = true
  try {
    const result = await resendConfirmation(order.value.id)
    if (result === 'sent') toast.success(t('ops.next.resent', { n: orderNo(order.value.number) }))
    else if (result === 'skipped') toast.info(t('ops.next.resendSkipped'))
    else toast.error(explain(new ApiError({ status: 409, code: result.code })))
    activityKey.value++
  } catch (e) {
    toast.error(explain(e))
  } finally {
    resending.value = false
  }
}

/** PATCH /orders/{order} and show the result. */
async function patch(body: Record<string, unknown>, done: string) {
  try {
    const res = await call(useApi().PATCH('/orders/{order}', { params: { ...inWorkspace(), path: { order: id.value } }, body }))
    if (res.data) order.value = res.data
    activityKey.value++
    toast.success(done)
    return true
  } catch (e) {
    toast.error(explain(e))
    return false
  }
}

// Address: the form itself is OrderAddressCard's
const editing = ref(false)
function startEdit() {
  editing.value = true
  void nextTick(() => document.getElementById('order-address')?.scrollIntoView({ block: 'start' }))
}
// "Fix address" on the board lands here with ?edit=address: open the form once the order is loaded (and drop the
// query, so a refresh or Back does not reopen it).
watch(() => [order.value?.id, route.query.edit, permsLoaded.value] as const, ([loaded, edit, perms]) => {
  if (!loaded || !perms || edit !== 'address') return
  if (canUpdate.value) startEdit()
  void router.replace({ query: { ...route.query, edit: undefined } })
}, { immediate: true })
// Note
const note = ref('')
watch(() => order.value?.note, (n) => (note.value = n ?? ''), { immediate: true })
const savingNote = ref(false)
const noteOpen = ref(false)
const noteField = ref<HTMLTextAreaElement | null>(null)
function openNote() {
  noteOpen.value = true
  void nextTick(() => noteField.value?.focus())
}
async function saveNote() {
  savingNote.value = true
  if (await patch({ note: note.value.trim() || null }, t('orders.noteSaved'))) noteOpen.value = false
  savingNote.value = false
}

// Owner
const owner = computed({
  get: () => order.value?.owner_id ?? '',
  set: (v: string) => void patch({ owner_id: v || null }, v ? t('orders.ownerSet') : t('orders.ownerCleared')),
})
const names = computed(() => Object.fromEntries(members.value.map((m) => [m.user_id ?? '', m.name ?? ''])))
const ownerOptions = computed(() => [{ value: '', label: t('board.ownerNone') }, ...members.value.map((m) => ({ value: m.user_id ?? '', label: m.user_id === session.user?.id ? t('inbox.youName') : m.name ?? '' }))])

// Confirm / cancel
const busy = ref<'confirm' | 'cancel' | null>(null)
const changeCard = ref<HTMLElement[] | null>(null)
const cancelOpen = ref(false)
const reason = ref('')
const reasonCode = ref<CancelReasonCode | ''>('')
// The signature (M6): the chip plays at the press and stays; a refusal puts the old chip back and says why.
const trikd = useTrikd({ stay: true })
const firstConfirm = useFirstConfirm()
watch(id, () => trikd.undo())
// The chip belongs to a confirmed order: when it moves on (shipped, cancelled by a teammate) its real status shows.
watch(() => order.value?.status, (s) => { if (s && s !== 'confirmed' && busy.value !== 'confirm') trikd.undo() })
const title = ref<HTMLElement | null>(null)
async function act(action: 'confirm' | 'cancel') {
  if (!order.value || busy.value) return
  busy.value = action
  if (action === 'confirm') {
    trikd.play()
    // the pressed button goes away: the keyboard goes to the order's number, not to the top of the page
    void nextTick(() => { if (!document.activeElement || document.activeElement === document.body) title.value?.focus({ preventScroll: true }) })
  }
  cancelOpen.value = false
  try {
    const p = { ...inWorkspace(), path: { order: order.value.id } }
    const res = action === 'confirm'
      ? await call(useApi().POST('/orders/{order}/confirm', { params: p }))
      : await call(useApi().POST('/orders/{order}/cancel', { params: p, body: { ...(reason.value.trim() ? { reason: reason.value.trim() } : {}), ...(reasonCode.value ? { reason_code: reasonCode.value } : {}) } }))
    if ((res as { data?: Order }).data) order.value = (res as { data: Order }).data
    activityKey.value++
    // no toast for a confirm: the chip is the message (and is announced)
    if (action === 'confirm') void firstConfirm.celebrate()
    else toast.success(t('order.cancelledDone', { n: orderNo(order.value.number) }))
  } catch (e) {
    trikd.fail()
    toast.error(explain(e))
    void opsChanged() // it may have moved on, or gone through with the answer lost: show how it stands
  } finally {
    busy.value = null
    reason.value = ''
    reasonCode.value = ''
  }
}

// ---- couriers: the label of a booked shipment, and a return of a delivered order ----
const { view } = useFeatures()
const couriersOn = computed(() => view('couriers') === 'on')
const canLabel = computed(() => couriersOn.value && can('couriers.shipments.create') && !!order.value && hasLabel(order.value))
const canReturn = computed(() => couriersOn.value && can('couriers.returns.request') && order.value?.status === 'delivered')
const recording = ref(false)

const chat = computed(() => (order.value?.conversation_id ? { path: '/inbox', query: { c: order.value.conversation_id } } : null))
const tel = computed(() => {
  const p = order.value?.customer?.phone
  return p && !isMaskedPhone(p) ? `tel:+${p.replace(/\D/g, '')}` : null
})
const canAct = computed(() => canConfirm.value && isOpen.value)
// Held, or waiting for its deposit: the API refuses a confirm, and the card below has the way out (release, record, waive).
const block = computed(() => (order.value?.hold ? 'held' : order.value?.deposit?.status === 'requested' ? 'deposit' : null))
const needsFix = computed(() => !!order.value?.address?.needs_fix || order.value?.next_action === 'fix_address')
const risk = computed(() => order.value?.risk_score ?? null)
const playing = computed(() => trikd.phase.value !== 'idle')

// One list of cards, dealt into two columns on a wide window and one on a narrow one, so the reading and tab order is
// always the order on screen.
const wide = useMediaQuery('(min-width: 1024px)')
const COLUMNS = {
  wide: [['change', 'items', 'timeline', 'place'], ['customer', 'powerups', 'risk', 'profit', 'returns']],
  narrow: [['change', 'customer', 'items', 'powerups', 'risk', 'place', 'returns', 'profit', 'timeline']],
} as const
const columns = computed(() => (wide.value ? COLUMNS.wide : COLUMNS.narrow))
</script>

<template>
  <UiFrame>
    <template #topbar>
      <NuxtLink to="/orders" class="relative inline-flex items-center gap-1 text-muted hit-44 hover:text-ink"><UiIcon name="arrowStart" :size="14" />{{ t('nav.orders') }}</NuxtLink>
      <span class="text-muted" aria-hidden="true">/</span>
      <h1 v-if="order" ref="title" tabindex="-1" class="font-display text-h1 font-bold outline-none"><bdi dir="ltr">#{{ orderNo(order.number) }}</bdi></h1>
      <h1 v-else class="sr-only">{{ t(status === 'pending' ? 'orders.loadingOne' : 'orders.notFound') }}</h1>
      <template v-if="order">
        <span class="flex flex-wrap items-center gap-1.5 max-md:hidden">
          <UiTrikChip v-if="playing" playing /><OrderStatusChip v-else :status="order.status" />
          <UiChip>{{ t(`orders.pay.${paymentKind(order)}`) }}</UiChip>
          <OrderFlags :order="order" />
          <UiChip v-if="risk !== null" :tone="({ high: 'bad', medium: 'warn', low: 'mute' } as const)[riskLevel(risk, riskLine)]">{{ t('order.page.riskChip', { n: risk }) }}</UiChip>
        </span>
        <div class="ms-auto flex items-center gap-2">
          <UiButton v-if="chat" :to="chat" size="sm" variant="secondary" class="max-desk:hidden"><UiIcon name="chat" :size="14" />{{ t('board.openChat') }}</UiButton>
          <UiButton v-if="canLabel" :to="{ path: '/orders/labels', query: { ids: order.id } }" size="sm" variant="secondary" class="max-md:hidden"><UiIcon name="print" :size="14" />{{ t('order.page.label') }}</UiButton>
          <UiButton v-if="canUpdate && !editing" size="sm" variant="secondary" class="max-desk:hidden" @click="startEdit"><UiIcon name="edit" :size="14" />{{ t('order.page.edit') }}</UiButton>
          <UiButton v-if="canAct" size="sm" variant="danger-quiet" class="max-desk:hidden" :disabled="!!busy" @click="cancelOpen = true">{{ t('order.cancel') }}</UiButton>
          <UiMenu v-if="chat || canLabel || canUpdate || canAct || canReturn || tel" :label="t('order.page.more')" placement="end" width="w-60" :class="canReturn || canResendConfirmation(order) ? '' : 'desk:hidden'">
            <template #trigger="{ toggle, attrs }"><UiButton size="sm" variant="secondary" icon="more" :label="t('order.page.more')" v-bind="attrs" @click="toggle" /></template>
            <template #default="{ close }">
              <UiMenuItem v-if="canAct && canResendConfirmation(order)" icon="send" :disabled="resending || !!busy" @click="close(); resend()">{{ t('ops.next.resend') }}</UiMenuItem>
              <UiMenuItem v-if="canReturn" icon="undo" @click="close(); recording = true">{{ t('order.page.recordReturn') }}</UiMenuItem>
              <UiMenuItem v-if="chat" class="desk:hidden" icon="chat" :to="chat">{{ t('board.openChat') }}</UiMenuItem>
              <UiMenuItem v-if="canLabel" class="md:hidden" icon="print" :to="{ path: '/orders/labels', query: { ids: order.id } }">{{ t('order.page.label') }}</UiMenuItem>
              <UiMenuItem v-if="canUpdate" class="desk:hidden" icon="edit" @click="close(); startEdit()">{{ t('order.page.edit') }}</UiMenuItem>
              <UiMenuItem v-if="canAct" class="desk:hidden" icon="x" tone="danger" @click="close(); cancelOpen = true">{{ t('order.cancel') }}</UiMenuItem>
            </template>
          </UiMenu>
          <template v-if="canAct && !playing">
            <UiButton v-if="!needsFix && !block" class="max-md:hidden" size="sm" :variant="step === 'review_change' ? 'secondary' : 'primary'" :disabled="!!busy" @click="act('confirm')"><UiIcon name="check" :size="14" />{{ t('order.confirm') }}</UiButton>
            <UiButton v-else-if="needsFix && canUpdate && !editing" class="max-md:hidden" size="sm" @click="startEdit">{{ t('orders.fixAddress') }}</UiButton>
          </template>
        </div>
      </template>
    </template>

    <!-- Loading: the two columns of cards -->
    <div v-if="status === 'pending' && !order" class="grid flex-1 content-start gap-4 bg-surface-page px-gutter py-4 lg:grid-cols-[minmax(0,1fr)_20rem] desk:grid-cols-[minmax(0,1fr)_23.75rem]" aria-busy="true">
      <div class="space-y-4"><UiSkeleton class="h-64 w-full !rounded-card" /><UiSkeleton class="h-72 w-full !rounded-card" /></div>
      <div class="space-y-4"><UiSkeleton class="h-32 w-full !rounded-card" /><UiSkeleton class="h-56 w-full !rounded-card" /></div>
    </div>
    <UiErrorState v-else-if="loadError" class="m-gutter" :message="loadError" :request-id="loadRequestId" support-to="/support" @retry="refresh()" />
    <UiEmptyState v-else-if="error || !order" class="m-gutter" icon="orders" :title="t('orders.notFound')" :body="t('orders.notFoundBody')">
      <UiButton to="/orders" variant="secondary" size="sm">{{ t('orders.back') }}</UiButton>
    </UiEmptyState>

    <div v-else class="flex flex-1 flex-col bg-surface-page">
      <div class="flex flex-1 flex-col gap-3 px-gutter py-4 md:gap-4">
        <div class="flex flex-wrap items-center gap-1.5 md:hidden">
          <UiTrikChip v-if="playing" playing /><OrderStatusChip v-else :status="order.status" />
          <UiChip>{{ t(`orders.pay.${paymentKind(order)}`) }}</UiChip>
          <OrderFlags :order="order" />
          <UiChip v-if="risk !== null" :tone="({ high: 'bad', medium: 'warn', low: 'mute' } as const)[riskLevel(risk, riskLine)]">{{ t('order.page.riskChip', { n: risk }) }}</UiChip>
        </div>

        <UiAlert v-if="needsFix" tone="warning">
          {{ t('orders.fixBanner') }}
          <UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" />
        </UiAlert>
        <UiAlert v-if="needsDecision(order.change_request)" tone="warning">
          {{ t('order.next.review_change') }}
          <template #action><UiButton size="sm" variant="secondary" @click="changeCard?.[0]?.scrollIntoView({ block: 'start' }); changeCard?.[0]?.focus()">{{ t('ops.change.review') }}</UiButton></template>
        </UiAlert>
        <UiAlert v-else-if="canAct && block" :tone="block === 'held' ? 'warning' : 'info'" :icon="block === 'held' ? undefined : 'clock'">{{ t(`board.panel.blocked.${block}`) }}</UiAlert>
        <UiAlert v-else-if="step === 'resend_deposit_link'" tone="info" icon="clock">{{ t('order.next.resend_deposit_link') }}</UiAlert>

        <div class="grid items-start gap-3 md:gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] desk:grid-cols-[minmax(0,1fr)_23.75rem]">
          <div v-for="(cards, c) in columns" :key="c" class="flex min-w-0 flex-col gap-3 md:gap-4">
            <template v-for="card in cards" :key="card">
              <!-- What the customer asked to change (#111) -->
              <div v-if="card === 'change'" ref="changeCard" tabindex="-1" class="rounded-card outline-none empty:hidden">
                <ChangeRequestCard :order="order" :can-update="canUpdate" :can-reply="can('inbox.conversations.reply')" class="rounded-card border border-indigo bg-surface p-4" @changed="opsChanged" />
              </div>
              <OrderItemsCard v-else-if="card === 'items'" :order="order" :placed="placedAt" />
              <OrderActivity v-else-if="card === 'timeline'" :order-id="order.id" :refresh-key="activityKey" :level="2" :names="names" class="rounded-card border border-line bg-surface p-4">
                <template v-if="canUpdate && !noteOpen" #actions><UiButton size="sm" variant="secondary" @click="openNote"><UiIcon name="edit" :size="14" />{{ t(order.note ? 'order.page.editNote' : 'order.page.addNote') }}</UiButton></template>
                <template #note>
                  <form v-if="noteOpen" class="mt-3" @submit.prevent="saveNote">
                    <label for="order-note" class="font-medium">{{ t('orders.note') }}</label>
                    <textarea id="order-note" ref="noteField" v-model="note" rows="3" maxlength="2000" dir="auto" aria-describedby="order-note-hint" class="mt-1.5 w-full rounded-control border border-line-strong bg-surface px-3 py-2 text-body text-ink outline-none focus:border-indigo focus:shadow-focus" />
                    <div class="mt-1.5 flex flex-wrap items-center gap-2">
                      <p id="order-note-hint" class="text-caption text-muted">{{ t('orders.noteHint') }}</p>
                      <span class="ms-auto flex gap-2">
                        <UiButton variant="ghost" size="sm" @click="note = order.note ?? ''; noteOpen = false">{{ t('orders.discard') }}</UiButton>
                        <UiButton type="submit" size="sm" :loading="savingNote" :disabled="note === (order.note ?? '')">{{ t('orders.saveNote') }}</UiButton>
                      </span>
                    </div>
                  </form>
                  <div v-else-if="order.note" class="mt-2.5 rounded-control bg-warning-bg px-3 py-2">
                    <p class="text-caption font-medium text-warning">{{ t('orders.note') }}</p>
                    <p class="break-words whitespace-pre-line" dir="auto">{{ order.note }}</p>
                  </div>
                </template>
              </OrderActivity>
              <div v-else-if="card === 'place'" class="grid items-start gap-3 md:gap-4 xl:grid-cols-2">
                <OrderAddressCard v-model:editing="editing" :order="order" :can-update="canUpdate" :pending="isOpen" :refresh-key="activityKey" :save="patch" @asked="activityKey++" />
                <div class="flex min-w-0 flex-col gap-3 md:gap-4">
                  <OrderCourierCard :order-id="order.id" :area="order.address?.area" :refresh-key="activityKey" />
                  <!-- Shipping (#113, #114) -->
                  <ShipmentCard :order="order" :can-book="can('couriers.shipments.create')" class="rounded-card border border-line bg-surface p-4" @booked="opsChanged" />
                </div>
              </div>
              <OrderCustomerCard v-else-if="card === 'customer'" v-model:owner="owner" :order="order" :owner-options="ownerOptions" :can-update="canUpdate" />
              <!-- Hold, deposit and the confirmation ladder (#190–#194) -->
              <OrderPowerups v-else-if="card === 'powerups'" :order="order" @changed="opsChanged" />
              <OrderRisk v-else-if="card === 'risk'" :order-id="order.id" :refresh-key="activityKey" :level="2" all class="rounded-card border border-line bg-surface p-4" />
              <OrderProfitCard v-else-if="card === 'profit'" :order-id="order.id" :refresh-key="activityKey" />
              <OrderReturnsCard v-else-if="card === 'returns'" :order-id="order.id" :refresh-key="activityKey" />
            </template>
          </div>
        </div>
      </div>

      <UiBottomBar v-if="chat || tel || (canAct && !playing && !block)" :label="t('order.page.actions')" phone-only>
        <UiButton v-if="chat" class="!flex-none" size="lg" variant="secondary" icon="chat" :label="t('board.openChat')" :to="chat" />
        <UiButton v-if="tel" class="!flex-none" size="lg" variant="secondary" icon="call" :label="t('order.page.call')" :to="tel" />
        <template v-if="canAct && !playing">
          <UiButton v-if="!needsFix && !block" size="lg" :disabled="!!busy" @click="act('confirm')"><UiIcon name="check" :size="18" />{{ t('order.confirm') }}</UiButton>
          <UiButton v-else-if="needsFix && canUpdate && !editing" size="lg" @click="startEdit">{{ t('orders.fixAddress') }}</UiButton>
        </template>
      </UiBottomBar>

      <UiModal v-model="cancelOpen" size="sm" :title="t('order.cancelTitle', { n: orderNo(order.number) })">
        <p class="text-body text-muted">{{ t('order.cancelBody') }}</p>
        <div class="mt-4"><CancelReasonSelect v-model="reasonCode" /></div>
        <div class="mt-3"><UiInput v-model="reason" :label="t('board.reason')" :hint="t('board.reasonHint')" /></div>
        <template #footer>
          <UiButton variant="secondary" @click="cancelOpen = false">{{ t('order.keep') }}</UiButton>
          <UiButton variant="danger" @click="act('cancel')">{{ t('order.cancelYes') }}</UiButton>
        </template>
      </UiModal>
      <ReturnRecordDialog v-model="recording" :order="order" @recorded="opsChanged" />
      <FirstConfirmMoment />
    </div>
  </UiFrame>
</template>
