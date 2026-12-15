<script setup lang="ts">
import type { CancelReasonCode, AddressForm } from '../../utils/orders'
import type { components } from '~/types/api'
import { addressBody, addressForm, addressLooksComplete, missingAddressFields } from '../../utils/orders'
import { orderTone } from '../../../inbox/utils/inbox'
import { resendConfirmation, useOpsError } from '../../composables/useOrderOps'
import { canResendConfirmation, needsDecision, nextStep } from '../../utils/ops'

type Order = components['schemas']['Order']

const { t, locale } = useI18n()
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
// "22:43" today, "Tue · 22:43" before (shortTime is already the time for today).
const placedAt = computed(() => {
  const iso = order.value?.placed_at
  if (!iso) return ''
  const short = shortTime(iso, locale.value)
  const clock = clockTime(iso, locale.value)
  return short === clock ? clock : `${short} · ${clock}`
})
const canUpdate = computed(() => can('orders.orders.update'))
const canConfirm = computed(() => can('orders.orders.confirm'))
const isOpen = computed(() => !!order.value && ['new', 'confirming', 'awaiting_deposit'].includes(order.value.status))
const activityKey = ref(0)
const money = (m?: Order['total']) => formatMoney(m, locale.value)

const explain = useOpsError()
const step = computed(() => nextStep(order.value))

// The order changes elsewhere too (the customer answers, the courier reports, a teammate decides): refetch it.
const soon = settle(() => refresh().then(() => activityKey.value++))
onRealtime((e) => ((e.type === 'order.updated' && e.id === id.value) || (e.type === 'change_request.updated' && e.order_id === id.value) || e.type === 'resync') && soon())
async function opsChanged() {
  await refresh()
  activityKey.value++
}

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

// Address
const editing = ref(false)
const address = ref<AddressForm>(addressForm(null))
const savingAddress = ref(false)
function startEdit() {
  address.value = addressForm(order.value?.address)
  addressTried.value = false
  editing.value = true
}
const addressTried = ref(false)
// "Fix address" on the board lands here with ?edit=address: open the form once the order is loaded (and drop the
// query, so a refresh or Back does not reopen it).
watch(() => [order.value?.id, route.query.edit, permsLoaded.value] as const, ([loaded, edit, perms]) => {
  if (!loaded || !perms || edit !== 'address') return
  if (canUpdate.value) startEdit()
  void router.replace({ query: { ...route.query, edit: undefined } })
}, { immediate: true })
const missing = computed(() => (addressTried.value ? missingAddressFields(address.value) : []))
async function saveAddress() {
  // The API only takes a deliverable address (governorate, area, street): say what's missing before sending.
  addressTried.value = true
  if (missing.value.length) return
  savingAddress.value = true
  // A fixed, complete address clears the "needs fix" flag (the API records address_fixed).
  const body: Record<string, unknown> = { address: addressBody(address.value) }
  if (order.value?.address?.needs_fix && addressLooksComplete(address.value)) body.address_needs_fix = false
  if (await patch(body, t('orders.addressSaved'))) editing.value = false
  savingAddress.value = false
}
const governorates = useGovernorates()
const addressLines = computed(() => {
  const a = order.value?.address
  if (!a) return []
  // The API's `line` is the whole address for people (street … area, governorate — landmark): show it alone.
  if (a.line) return [a.line]
  return [
    [a.street, a.building && `${t('order.building')} ${a.building}`, a.floor && `${t('order.floor')} ${a.floor}`, a.apartment && `${t('orders.apartment')} ${a.apartment}`].filter(Boolean).join('، '),
    [a.area, governorates.nameOf(a.governorate)].filter(Boolean).join('، '),
    a.landmark ? `${t('orders.landmark')}: ${a.landmark}` : '',
  ].filter(Boolean)
})

// Note
const note = ref('')
watch(() => order.value?.note, (n) => (note.value = n ?? ''), { immediate: true })
const savingNote = ref(false)
async function saveNote() {
  savingNote.value = true
  await patch({ note: note.value.trim() || null }, t('orders.noteSaved'))
  savingNote.value = false
}

// Owner
const owner = computed({
  get: () => order.value?.owner_id ?? '',
  set: (v: string) => void patch({ owner_id: v || null }, v ? t('orders.ownerSet') : t('orders.ownerCleared')),
})
const ownerOptions = computed(() => [{ value: '', label: t('board.ownerNone') }, ...members.value.map((m) => ({ value: m.user_id ?? '', label: m.user_id === session.user?.id ? t('inbox.youName') : m.name ?? '' }))])

// Confirm / cancel
const busy = ref<'confirm' | 'cancel' | null>(null)
const changeCard = ref<HTMLElement | null>(null)
const cancelOpen = ref(false)
const reason = ref('')
const reasonCode = ref<CancelReasonCode | ''>('')
async function act(action: 'confirm' | 'cancel') {
  if (!order.value) return
  busy.value = action
  cancelOpen.value = false
  try {
    const p = { ...inWorkspace(), path: { order: order.value.id } }
    const res = action === 'confirm'
      ? await call(useApi().POST('/orders/{order}/confirm', { params: p }))
      : await call(useApi().POST('/orders/{order}/cancel', { params: p, body: { ...(reason.value.trim() ? { reason: reason.value.trim() } : {}), ...(reasonCode.value ? { reason_code: reasonCode.value } : {}) } }))
    if ((res as { data?: Order }).data) order.value = (res as { data: Order }).data
    activityKey.value++
    toast.success(t(action === 'confirm' ? 'order.confirmedDone' : 'order.cancelledDone', { n: orderNo(order.value.number) }))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    busy.value = null
    reason.value = ''
    reasonCode.value = ''
  }
}
</script>

<template>
  <UiPage width="wide">
    <NuxtLink to="/orders" class="relative inline-flex items-center gap-1.5 text-sm font-semibold text-indigo hit-44 hover:underline"><UiIcon name="arrowStart" :size="16" />{{ t('nav.orders') }}</NuxtLink>

    <!-- Loading: the header, then the two columns of cards -->
    <div v-if="status === 'pending' && !order" class="mt-4" aria-busy="true">
      <h1 class="sr-only">{{ t('orders.loadingOne') }}</h1>
      <div class="flex flex-wrap items-center gap-3"><UiSkeleton class="h-9 w-32" /><UiSkeleton class="h-6 w-20 !rounded-chip" /><span class="flex-1" /><UiSkeleton class="h-11 w-28" /></div>
      <div class="mt-6 grid gap-6 lg:grid-cols-[1.5fr_1fr]">
        <div class="space-y-6"><UiSkeleton class="h-64 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
        <div class="space-y-6"><UiSkeleton class="h-32 w-full !rounded-card" /><UiSkeleton class="h-48 w-full !rounded-card" /></div>
      </div>
    </div>
    <UiErrorState v-else-if="loadError" :message="loadError" :request-id="loadRequestId" @retry="refresh()" />
    <UiEmptyState v-else-if="error || !order" icon="orders" :title="t('orders.notFound')" :body="t('orders.notFoundBody')">
      <UiButton to="/orders" variant="secondary" size="sm">{{ t('orders.back') }}</UiButton>
    </UiEmptyState>

    <template v-else>
      <!-- Header -->
      <header class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2">
        <h1 class="font-display text-h1 font-bold tracking-[-0.02em] lg:text-h1-lg" dir="ltr">#{{ orderNo(order.number) }}</h1>
        <UiBadge :tone="orderTone(order.status)"><BrandMark v-if="order.status === 'confirmed'" tone="ink" :size="18" />{{ t(`order.status.${order.status}`) }}</UiBadge>
        <span class="text-muted">{{ t(`board.source.${order.source ?? 'chat'}`) }} · {{ placedAt }}</span>
        <OrderFlags :order="order" />
        <span class="flex-1" />
        <div v-if="canConfirm && isOpen" class="flex gap-2 max-sm:w-full max-sm:[&>*]:flex-1">
          <UiButton v-if="canResendConfirmation(order)" variant="secondary" :loading="resending" :disabled="!!busy" @click="resend">{{ t('ops.next.resend') }}</UiButton>
          <UiButton v-if="order.next_action !== 'fix_address'" :variant="step === 'review_change' ? 'secondary' : 'primary'" :loading="busy === 'confirm'" :disabled="!!busy" @click="act('confirm')"><UiIcon name="check" :size="18" />{{ t('order.confirm') }}</UiButton>
          <UiButton v-else-if="canUpdate && !editing" @click="startEdit">{{ t('orders.fixAddress') }}</UiButton>
          <UiButton variant="secondary" class="!text-danger" :disabled="!!busy" @click="cancelOpen = true">{{ t('order.cancel') }}</UiButton>
        </div>
      </header>

      <p v-if="order.address?.needs_fix || order.next_action === 'fix_address'" class="mt-5 flex items-start gap-2 rounded-xl bg-warning-bg px-4 py-3 text-body text-warning">
        <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" /><span class="flex-1">{{ t('orders.fixBanner') }}</span>
        <UiHelp :title="t('help.needsFix.title')" :text="t('help.needsFix.body')" :href="helpUrl('address-capture', locale)" />
      </p>

      <p v-if="needsDecision(order.change_request)" class="mt-5 flex flex-wrap items-center gap-2 rounded-xl bg-warning-bg px-4 py-3 text-body text-warning">
        <UiIcon name="alert" :size="18" class="shrink-0" /><span class="min-w-0 flex-1">{{ t('order.next.review_change') }}</span>
        <UiButton size="sm" variant="secondary" @click="changeCard?.scrollIntoView({ block: 'start' }); changeCard?.focus()">{{ t('ops.change.review') }}</UiButton>
      </p>
      <p v-else-if="step === 'resend_deposit_link'" class="mt-5 flex items-start gap-2 rounded-xl bg-paper px-4 py-3 text-body text-muted">
        <UiIcon name="clock" :size="18" class="mt-0.5 shrink-0" />{{ t('order.next.resend_deposit_link') }}
      </p>

      <div class="mt-6 grid gap-6 lg:grid-cols-[1.5fr_1fr]">
        <div class="space-y-6">
          <!-- What the customer asked to change (#111) -->
          <div ref="changeCard" tabindex="-1" class="rounded-card outline-none empty:hidden">
            <ChangeRequestCard :order="order" :can-update="canUpdate" :can-reply="can('inbox.conversations.reply')" class="rounded-card border border-line bg-surface p-4 sm:p-6" @changed="opsChanged" />
          </div>

          <!-- Items -->
          <section class="rounded-card border border-line bg-surface" :aria-label="t('orders.items')">
            <h2 class="px-4 sm:px-6 pt-5 text-lg font-bold">{{ t('orders.items') }}</h2>
            <div class="mt-3 overflow-x-auto">
            <table class="w-full text-body">
              <thead><tr class="border-y border-line text-caption text-muted"><th scope="col" class="px-4 sm:px-6 py-2.5 text-start font-medium">{{ t('orders.item') }}</th><th scope="col" class="px-3 py-2.5 text-end font-medium">{{ t('orders.qty') }}</th><th scope="col" class="px-3 py-2.5 text-end font-medium">{{ t('orders.price') }}</th><th scope="col" class="px-4 sm:px-6 py-2.5 text-end font-medium">{{ t('order.total') }}</th></tr></thead>
              <tbody>
                <tr v-for="(i, n) in order.items" :key="n" class="border-b border-line">
                  <td class="px-4 sm:px-6 py-3"><div class="font-medium"><bdi>{{ i.title }}</bdi></div><div v-if="i.variant || i.sku" class="text-caption text-muted"><bdi>{{ [i.variant, i.sku].filter(Boolean).join(' · ') }}</bdi></div></td>
                  <td class="px-3 py-3 text-end tabular-nums">{{ i.quantity }}</td>
                  <td class="px-3 py-3 text-end tabular-nums" dir="ltr">{{ money(i.unit_price) }}</td>
                  <td class="px-4 sm:px-6 py-3 text-end font-medium tabular-nums" dir="ltr">{{ money(i.total) }}</td>
                </tr>
              </tbody>
            </table>
            </div>
            <dl class="space-y-1.5 px-4 sm:px-6 py-4 text-body">
              <div class="flex justify-between"><dt class="text-muted">{{ t('orders.subtotal') }}</dt><dd class="tabular-nums" dir="ltr">{{ money(order.subtotal) }}</dd></div>
              <div class="flex justify-between"><dt class="text-muted">{{ t('orders.shipping') }}</dt><dd class="tabular-nums" dir="ltr">{{ money(order.shipping) }}</dd></div>
              <div v-if="order.discount?.amount" class="flex justify-between"><dt class="text-muted">{{ t('orders.discount') }}</dt><dd class="tabular-nums" dir="ltr">−{{ money(order.discount) }}</dd></div>
              <div class="flex justify-between border-t border-line pt-2 text-lg font-bold"><dt>{{ t('order.total') }}</dt><dd class="tabular-nums" dir="ltr">{{ money(order.total) }}</dd></div>
              <div class="flex justify-between">
                <dt class="flex items-center gap-1 text-muted">{{ order.payment_method === 'cod' ? t('order.cod') : t('board.prepaid') }}<UiHelp :title="t('help.payment.title')" :text="t('help.payment.body')" :href="helpUrl('board-row', locale)" side="top" /></dt>
                <dd class="tabular-nums" dir="ltr">{{ money(order.cod_amount) }}</dd>
              </div>
            </dl>
          </section>

          <!-- Shipping (#113, #114) -->
          <ShipmentCard :order="order" :can-book="can('couriers.shipments.create')" class="rounded-card border border-line bg-surface p-4 sm:p-6" @booked="opsChanged" />

          <!-- Note -->
          <section class="rounded-card border border-line bg-surface p-4 sm:p-6">
            <label for="order-note" class="text-lg font-bold">{{ t('orders.note') }}</label>
            <p class="mt-1 text-sm text-muted">{{ t('orders.noteHint') }}</p>
            <textarea id="order-note" v-model="note" rows="3" maxlength="2000" dir="auto" :disabled="!canUpdate" class="mt-3 w-full rounded-lg border border-line px-3.5 py-2.5 text-body outline-none focus:border-indigo disabled:bg-paper" />
            <div v-if="canUpdate" class="mt-3 flex justify-end">
              <UiButton size="sm" variant="secondary" :loading="savingNote" :disabled="note === (order.note ?? '')" @click="saveNote">{{ t('orders.saveNote') }}</UiButton>
            </div>
          </section>
        </div>

        <div class="space-y-6">
          <!-- Customer -->
          <section class="rounded-card border border-line bg-surface p-4 sm:p-6" :aria-label="t('inbox.customer')">
            <div class="flex items-center gap-3">
              <UiAvatar :id="order.contact_id" :name="order.customer?.name || '?'" size="lg" />
              <div class="min-w-0">
                <p class="truncate text-lg font-bold"><bdi>{{ order.customer?.name || formatPhone(order.customer?.phone) }}</bdi></p>
                <p class="text-sm text-muted" dir="ltr">{{ formatPhone(order.customer?.phone) }}</p>
              </div>
            </div>
            <div class="mt-4"><UiSelect v-model="owner" :label="t('orders.owner')" :options="ownerOptions" :class="{ 'pointer-events-none opacity-60': !canUpdate }" /></div>
          </section>

          <!-- Address -->
          <section class="rounded-card border border-line bg-surface p-4 sm:p-6" :aria-label="t('order.address')">
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
              <h2 class="text-lg font-bold">{{ t('order.address') }}</h2>
              <UiBadge v-if="order.address?.needs_fix || order.next_action === 'fix_address'" tone="warning"><UiIcon name="alert" :size="13" />{{ t('orders.needsFix') }}</UiBadge>
              <UiBadge v-else-if="order.address?.fixed_at" tone="success">{{ t('orders.fixed') }}</UiBadge>
            </div>

            <form v-if="editing" class="mt-4 space-y-3" novalidate @submit.prevent="saveAddress">
              <AddressFields v-model="address" :missing="missing" required />
              <p v-if="missing.length" role="alert" class="text-sm text-danger">{{ t('orders.addressNeeds') }}</p>
              <div class="flex justify-end gap-2 pt-1">
                <UiButton variant="ghost" size="sm" @click="editing = false">{{ t('orders.discard') }}</UiButton>
                <UiButton type="submit" size="sm" :loading="savingAddress">{{ t('orders.saveAddress') }}</UiButton>
              </div>
            </form>
            <template v-else>
              <div v-if="addressLines.length" class="mt-3 space-y-0.5 text-body">
                <p v-for="(l, i) in addressLines" :key="i" :class="i ? 'text-muted' : ''"><bdi>{{ l }}</bdi></p>
              </div>
              <p v-else class="mt-3 text-muted">{{ t('orders.noAddress') }}</p>
              <p v-if="order.address?.raw && order.address?.line" class="mt-3 rounded-lg bg-paper px-3 py-2 text-sm text-muted">{{ t('orders.asWritten') }}: <bdi>{{ order.address.raw }}</bdi></p>
              <div v-if="canUpdate" class="mt-4 flex flex-wrap gap-2">
                <UiButton size="sm" variant="secondary" @click="startEdit"><UiIcon name="rules" :size="15" />{{ t('orders.editAddress') }}</UiButton>
                <UiButton v-if="!order.address?.needs_fix" size="sm" variant="ghost" @click="patch({ address_needs_fix: true }, t('orders.flagged'))">{{ t('orders.flag') }}</UiButton>
                <UiButton v-else size="sm" variant="ghost" @click="patch({ address_needs_fix: false }, t('orders.unflagged'))">{{ t('orders.unflag') }}</UiButton>
              </div>
              <AddressConfidence :address="order.address" detail class="mt-5 border-t border-line pt-4" />
              <!-- Ask the customer: offered while the address needs fixing; afterwards only the request's outcome shows -->
              <AddressAsk :order-id="order.id" :pending="isOpen && (!!order.address?.needs_fix || order.next_action === 'fix_address')" :refresh-key="activityKey" class="mt-4 border-t border-line pt-4" @asked="activityKey++" />
            </template>
          </section>

          <!-- Hold, deposit and the confirmation ladder (#190–#194) -->
          <OrderPowerups :order="order" class="rounded-card border border-line bg-surface p-4 sm:p-6 empty:hidden" @changed="opsChanged" />

          <section class="rounded-card border border-line bg-surface p-4 sm:p-6">
            <OrderRisk :order-id="order.id" :refresh-key="activityKey" class="mb-6 border-b border-line pb-6" />
            <OrderActivity :order-id="order.id" :refresh-key="activityKey" />
          </section>
        </div>
      </div>

      <UiModal v-model="cancelOpen" size="sm" :title="t('order.cancelTitle', { n: orderNo(order.number) })">
        <p class="text-body leading-relaxed text-muted">{{ t('order.cancelBody') }}</p>
        <div class="mt-4"><CancelReasonSelect v-model="reasonCode" /></div>
        <div class="mt-3"><UiInput v-model="reason" :label="t('board.reason')" :hint="t('board.reasonHint')" /></div>
        <template #footer>
          <UiButton variant="secondary" @click="cancelOpen = false">{{ t('order.keep') }}</UiButton>
          <UiButton variant="danger" @click="act('cancel')">{{ t('order.cancelYes') }}</UiButton>
        </template>
      </UiModal>
    </template>
  </UiPage>
</template>
