<script setup lang="ts">
import type { Conversation, Order } from '../composables/useInbox'
import { useOrderForm } from '../composables/useOrderForm'
import { useOpsError } from '../../orders/composables/useOrderOps'
import { addressForm, addressLooksComplete } from '../../orders/utils/orders'
import { amount, areaMayTranslate, areaName, emptyTyped, pieces, swapLine, toWhom, typedErrors, typedLine, typedStarted, addressKnown, MAX_LINES, MAX_QUANTITY, type CatalogProduct, type FormLine, type Payment, type TypedErrors } from '../utils/orderForm'
import { useProductPictures } from '../../products/composables/useProductPictures'

/**
 * "New order" beside the chat (#112): the end panel, a drawer on a tablet, the whole screen on a phone. Real products with
 * Trik's prices (or typed lines, for a shop without a catalogue), the delivery fee from the shop's rates, a discount, cash on
 * delivery or a deposit first; one button sends it, and the customer gets one message. What ran out is a warning: the order
 * can go out knowingly. What is typed stays in this tab until the order is saved.
 *
 *   <ChatOrderForm :key="conversation.id" :conversation="conversation" @created="onCreated" @close="close" />
 */
const props = defineProps<{ conversation: Conversation; /** A phone: the form is the page. */ page?: boolean; /** The customer's orders as the chat has them: the end screen follows the new one. */ orders?: Order[] | null }>()
const emit = defineEmits<{ created: [Order]; close: [] }>()
const { t, locale } = useI18n()
const explain = useOpsError()
const toast = useToast()
const f = useOrderForm(props.conversation.id!)
const { draft, restored, start, loading, loadError, load, currency, quote, fresh, quoteFailed, sums, blocked, short, sending, placed, startAgain } = f
onMounted(load)

const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const num = (n: number) => formatNumber(n, locale.value)
const to = (name: string) => isolate(toWhom(name, locale.value))
const unit = computed(() => t(`inbox.orderForm.unit.${currency.value}`, currency.value))
const phone = computed(() => start.value?.customer_phone || props.conversation.contact?.phone || '')
const customer = computed(() => draft.value.name.trim() || start.value?.customer_name || props.conversation.contact?.name || '')
/** How the customer is called in a sentence: the first name, or "the customer". */
const who = computed(() => customer.value.trim().split(/\s+/)[0] || t('inbox.orderForm.customer'))

// ---------- products ----------
const searching = ref(false)
const root = ref<HTMLElement | null>(null)
const catalogue = computed(() => !!start.value?.catalogue.available && start.value.catalogue.has_products)
async function look(on: boolean) {
  searching.value = on
  await nextTick()
  if (on) root.value?.querySelector<HTMLElement>('input[type="search"]')?.focus()
  else root.value?.querySelector<HTMLElement>('[data-order-title]')?.focus()
}
const newest = ref<CatalogProduct[]>([])
const newestFailed = ref(false)
async function loadNewest() {
  newestFailed.value = false
  try {
    newest.value = (await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: { status: 'active', per_page: 5 } } }))).data ?? []
  } catch {
    newestFailed.value = true
  }
}
watch(catalogue, (on) => { if (on && !draft.value.lines.length) void loadNewest() }, { immediate: true })
const pictures = useProductPictures(() => [...draft.value.lines.map((l) => l.product_id), ...newest.value.map((p) => p.id)])
function add(line: FormLine) {
  const there = draft.value.lines.find((l) => l.key === line.key)
  if (there) there.quantity = Math.min(MAX_QUANTITY, there.quantity + 1)
  else if (draft.value.lines.length < MAX_LINES) draft.value.lines = [...draft.value.lines, line]
}
const remove = (key: string) => {
  draft.value.lines = draft.value.lines.filter((l) => l.key !== key)
  if (!draft.value.lines.length && catalogue.value && !newest.value.length) void loadNewest()
}
const swap = (key: string, to: { variant_id: string; title: string; price: number | null; stock: number | null }) => (draft.value.lines = swapLine(draft.value.lines, key, to))
/** The API's word on each line, while it answers what is on the screen. */
const said = (i: number) => (fresh.value ? quote.value?.lines[i] ?? null : null)

// ---------- typed by hand ----------
const typed = ref<TypedErrors>({})
const typedForm = ref<HTMLElement | null>(null)
function openTyped() {
  draft.value.typing = true
  void nextTick(() => typedForm.value?.querySelector('input')?.focus())
}
function addTyped(): boolean {
  typed.value = typedErrors(draft.value.typed, currency.value)
  const line = typedLine(draft.value.typed, currency.value)
  if (!line) {
    void nextTick(() => typedForm.value && focusFirstInvalid(typedForm.value))
    return false
  }
  add(line)
  draft.value.typed = emptyTyped()
  draft.value.typing = false
  return true
}
watch(() => draft.value.typed, () => { if (Object.keys(typed.value).length) typed.value = typedErrors(draft.value.typed, currency.value) }, { deep: true })
const err = (e?: string) => (e ? t(`create.err.${e}`) : undefined)
const typing = computed(() => draft.value.typing || (!!start.value && !catalogue.value && !draft.value.lines.length))

// ---------- delivery ----------
const governorates = useGovernorates()
const editing = ref(false)
const showFields = computed(() => editing.value || !addressKnown(draft.value.address))
/** No rate covers the place: its lists are here to change it, and stay once they are (a governorate is picked before its area). */
const placing = ref(false)
const address = computed({
  get: () => draft.value.address,
  set: (v) => { draft.value.address = v; draft.value.addressTouched = true },
})
const { districts } = useDistricts(() => (areaMayTranslate(draft.value.address.area, locale.value) ? draft.value.address.governorate : ''))
const area = computed(() => areaName(draft.value.address.area, districts.value, locale.value))
const place = computed(() => area.value || governorates.nameOf(draft.value.address.governorate) || '')
const placeLine = computed(() => [area.value, governorates.nameOf(draft.value.address.governorate)].filter((p): p is string => !!p).map(isolate).join(locale.value === 'ar' ? '، ' : ', '))
const streetLine = computed(() => {
  const a = draft.value.address
  const parts = [a.street.trim(), a.building.trim() && t('inbox.orderForm.building', { n: a.building.trim() }), a.floor.trim() && t('inbox.orderForm.floor', { n: a.floor.trim() }), a.apartment.trim() && t('inbox.orderForm.apartment', { n: a.apartment.trim() }), a.landmark.trim()].filter((p): p is string => !!p).map(isolate)
  return parts.join(locale.value === 'ar' ? '، ' : ', ') || isolate(a.raw.trim())
})
const from = computed(() => (draft.value.addressTouched ? null : start.value?.address?.order_number ?? null))
const shipping = computed(() => quote.value?.shipping ?? null)
watch(() => shipping.value?.reason, (reason) => { if (reason === 'not-covered') placing.value = true })
const days = computed(() => {
  const s = shipping.value
  if (!s || s.min_days === null || s.max_days === null) return ''
  return s.max_days <= 1 ? t(`inbox.orderForm.days.${s.max_days < 1 ? 'today' : 'one'}`) : s.min_days === 1 && s.max_days === 2 ? t('inbox.orderForm.days.oneOrTwo') : s.min_days === s.max_days ? t('inbox.orderForm.days.exact', { n: num(s.max_days) }, s.max_days) : t('inbox.orderForm.days.range', { a: num(s.min_days), b: num(s.max_days) }, s.max_days)
})
const wantsFee = computed(() => !!shipping.value && shipping.value.source !== 'rate')
const feeWhy = computed(() => {
  const reason = shipping.value?.reason
  if (reason === 'not-covered') return t('inbox.orderForm.noRate', { to: to(place.value) })
  return ''
})

const fee = computed(() => amount(draft.value.fee, currency.value))

// ---------- payment ----------
const discount = computed(() => amount(draft.value.discount, currency.value))
const deposit = computed(() => amount(draft.value.deposit ?? '', currency.value))
/** The shop's own suggestion fills the field, and follows the total until somebody types an amount; emptied and left, it comes back. */
const depositText = computed({
  get: () => draft.value.deposit ?? (quote.value?.deposit ? minorUnitsToInput(quote.value.deposit.suggested, currency.value) : ''),
  set: (v: string) => { draft.value.deposit = v },
})
const leaveDeposit = () => { if (!draft.value.deposit?.trim()) draft.value.deposit = null }
const methods = computed(() => (start.value?.payments ?? ['cod', 'paid']).map((value) => ({ value, label: t(`inbox.orderForm.pay.${value}`) })))
const payment = computed({ get: () => draft.value.payment, set: (v: string) => { draft.value.payment = v as Payment } })
const risk = computed(() => (payment.value === 'paid' || !draft.value.lines.length ? null : quote.value?.risk ?? null))
const depositMethod = computed(() => quote.value?.deposit ?? null)

// ---------- sending ----------
/** Cash on delivery, and the shop asks for confirmation: the customer gets the message. Otherwise the order is only saved. */
const asks = computed(() => payment.value === 'cod' && !!start.value?.confirmation.asks)
const action = computed(() => (payment.value === 'deposit' ? 'deposit' : asks.value ? 'ask' : 'save'))
const actionWords = computed(() => t(`inbox.orderForm.${short.value ? 'anyway' : 'action'}.${action.value}`))
const actionMoney = computed(() => money(payment.value === 'deposit' ? sums.value.deposit : sums.value.total))
const why = computed(() => {
  const b = blocked.value
  if (!b) return null
  if (b === 'line') return t('inbox.orderForm.why.line')
  if (b === 'needs-fee' && !draft.value.lines.length) return t('inbox.orderForm.why.no-items')
  return t(`inbox.orderForm.why.${b}`)
})
const after = computed(() => {
  if (short.value) return t('inbox.orderForm.after.short')
  if (payment.value === 'deposit') return t('inbox.orderForm.after.deposit')
  if (payment.value === 'paid') return t('inbox.orderForm.after.paid', { to: to(who.value) })
  if (asks.value) return t('inbox.orderForm.after.ask', { to: to(who.value) })
  return t(`inbox.orderForm.after.noAsk.${start.value?.confirmation.reason ?? 'off'}`)
})
const failed = ref('')
const changed = ref(false)
watch(draft, () => { failed.value = ''; changed.value = false }, { deep: true })
async function submit() {
  failed.value = ''
  changed.value = false
  if (typedStarted(draft.value.typed) && !addTyped()) return
  if (blocked.value) return
  try {
    const done = await f.submit()
    if (done === 'changed') {
      await nextTick() // after the watcher above
      changed.value = !blocked.value
    } else if (done === 'placed' && placed.value) {
      emit('created', placed.value.order as Order)
      await nextTick()
      root.value?.querySelector<HTMLElement>('[data-order-title]')?.focus()
      root.value?.scrollIntoView?.({ block: 'start' })
    }
  } catch (e) {
    const lost = e instanceof ApiError && (e.status === 0 || e.status >= 500)
    failed.value = lost ? t('inbox.orderForm.lost') : explain(e)
  }
}
const live = computed(() => props.orders?.find((o) => o.id === placed.value?.order.id) ?? null)
function again() {
  startAgain()
  editing.value = false
  placing.value = false
  toast.info(t('inbox.orderForm.startedAgain'))
}
const back = () => (searching.value ? void look(false) : emit('close'))
const useAddressAgain = () => { draft.value.address = addressForm(start.value?.address as never); draft.value.addressTouched = false; editing.value = false; placing.value = false }
</script>

<template>
  <div ref="root" class="flex min-h-full flex-col" data-order-form>
    <header class="sticky top-0 z-sticky flex shrink-0 items-center gap-2 border-b border-line px-3 py-2.5" :class="page ? 'bg-surface' : 'bg-surface-page'">
      <UiButton v-if="page || searching" icon="arrowStart" variant="ghost" :size="page ? 'md' : 'sm'" data-view-focus="order" :label="t(searching ? 'inbox.orderForm.backToOrder' : 'inbox.orderForm.back')" @click="back" />
      <div class="min-w-0 flex-1">
        <component :is="page ? 'h1' : 'h2'" tabindex="-1" data-order-title class="truncate text-title font-semibold outline-none">{{ placed ? t('inbox.orderForm.savedHead', { n: orderNo(placed.order.number) }) : t('inbox.orderForm.title') }}</component>
        <p class="truncate text-caption text-muted"><template v-if="customer"><bdi>{{ customer }}</bdi> · </template><bdi dir="ltr">{{ formatPhone(phone) }}</bdi></p>
      </div>
      <UiHelp v-if="!placed && !searching" :title="t('inbox.orderForm.title')" :text="t('help.chatOrder.body')" :href="helpUrl('order-from-chat', locale)" />
      <UiButton v-if="!page && !searching" icon="x" variant="ghost" size="sm" data-view-focus="order" :label="t('ui.close')" @click="emit('close')" />
    </header>

    <div v-if="loading" class="flex-1 space-y-2.5 p-3" aria-busy="true">
      <UiSkeleton class="h-56 w-full" /><UiSkeleton class="h-32 w-full" /><UiSkeleton class="h-28 w-full" />
    </div>
    <UiErrorState v-else-if="loadError" class="flex-1" compact :message="explain(loadError)" :request-id="loadError.problem.requestId" @retry="load" />

    <ChatOrderSaved v-else-if="placed" :placed="placed" :live="live" :name="who" :money="money" :sent="draft.lines" :pictures="pictures" @close="emit('close')" />

    <ChatOrderSearch v-else-if="searching" v-model:lines="draft.lines" :money="money" :can-add="!!start?.catalogue.can_add" @done="look(false)" @by-hand="look(false).then(openTyped)" />

    <template v-else>
      <div class="flex flex-1 flex-col gap-2.5 p-3">
        <UiAlert v-if="restored && draft.lines.length" tone="info">
          {{ t('inbox.orderForm.restored') }}
          <template #action><UiButton size="sm" variant="ghost" @click="again">{{ t('inbox.orderForm.startAgain') }}</UiButton></template>
        </UiAlert>

        <UiEndPanelSection :title="t('inbox.orderForm.items')" data-order-items>
          <template v-if="draft.lines.length" #end>{{ t('inbox.orderForm.pieces', { n: num(pieces(draft.lines)) }, pieces(draft.lines)) }}</template>
          <ul v-if="draft.lines.length" class="divide-y divide-line-soft">
            <ChatOrderLine
              v-for="(l, i) in draft.lines" :key="l.key" v-model:quantity="l.quantity" :line="l" :said="said(i)" :picture="l.product_id ? pictures[l.product_id] : null" :money="money"
              @remove="remove(l.key)" @swap="swap(l.key, $event)"
            />
          </ul>

          <template v-if="catalogue && !draft.lines.length && !typing">
            <button type="button" class="flex h-9 w-full items-center gap-2 rounded-control border border-line-strong bg-surface px-2.5 text-start text-muted hover:border-indigo max-md:h-11" data-order-search @click="look(true)">
              <UiIcon name="search" :size="16" />{{ t('create.pickSearch') }}
            </button>
            <p class="mt-3 text-caption font-medium text-muted">{{ t('inbox.orderForm.newest') }}</p>
            <UiErrorState v-if="newestFailed" compact :message="t('create.pickFailed')" @retry="loadNewest" />
            <UiSkeletonRows v-else-if="!newest.length" shape="list" :rows="4" />
            <ul v-else class="divide-y divide-line-soft">
              <ChatOrderPick v-for="p in newest" :key="p.id" :product="p" :picture="pictures[p.id]" :money="money" :lines="draft.lines" row @toggle="add" />
            </ul>
          </template>

          <!-- a product the catalogue doesn't have -->
          <div v-if="typing" ref="typedForm" class="space-y-2.5" :class="draft.lines.length ? 'mt-1 border-t border-line pt-3' : ''" role="group" :aria-label="t('inbox.orderForm.typed.title')">
            <p v-if="start && !start.catalogue.has_products" class="text-caption text-muted">
              {{ t(start.catalogue.available ? 'inbox.orderForm.typed.noProducts' : 'inbox.orderForm.typed.noCatalogue') }}
              <NuxtLink v-if="start.catalogue.can_add" to="/products" class="font-medium text-indigo hover:underline">{{ t('inbox.orderForm.typed.addProducts') }}</NuxtLink>
            </p>
            <UiInput v-model="draft.typed.title" dir="auto" autocomplete="off" maxlength="255" :label="t('inbox.orderForm.typed.name')" :error="err(typed.title)" />
            <div class="grid grid-cols-2 gap-2">
              <UiInput v-model="draft.typed.variant" dir="auto" autocomplete="off" maxlength="255" :label="t('create.variant')" :placeholder="t('create.optional')" />
              <UiInput v-model="draft.typed.price" dir="ltr" inputmode="decimal" autocomplete="off" :label="t('inbox.orderForm.typed.price')" :suffix="unit" :error="err(typed.price)" @keydown.enter.prevent="addTyped" />
            </div>
            <div class="flex gap-2">
              <UiButton variant="secondary" class="max-md:h-11" @click="addTyped"><UiIcon name="plus" :size="16" />{{ t('inbox.orderForm.typed.add') }}</UiButton>
              <UiButton v-if="draft.lines.length || catalogue" variant="ghost" class="max-md:h-11" @click="draft.typed = emptyTyped(); typed = {}; draft.typing = false">{{ t('ui.cancel') }}</UiButton>
            </div>
          </div>

          <template v-else>
            <UiButton v-if="draft.lines.length && catalogue" variant="secondary" block class="mt-1 max-md:h-11" data-order-search @click="look(true)"><UiIcon name="search" :size="16" />{{ t('inbox.orderForm.addProduct') }}</UiButton>
            <button type="button" class="mt-1 flex min-h-11 items-center gap-2 text-start font-medium text-indigo" data-order-typed @click="openTyped"><UiIcon :name="catalogue ? 'edit' : 'plus'" :size="16" />{{ t(catalogue ? 'inbox.orderForm.byHand' : 'inbox.orderForm.addProduct') }}</button>
          </template>
        </UiEndPanelSection>

        <UiEndPanelSection :title="t('inbox.orderForm.delivery')" data-order-delivery>
          <template #end>
            <UiButton v-if="!showFields" size="sm" variant="ghost" @click="editing = true">{{ t('inbox.orderForm.edit') }}</UiButton>
            <UiButton v-else-if="editing" size="sm" variant="ghost" @click="editing = false">{{ t('inbox.orderForm.doneEditing') }}</UiButton>
          </template>
          <template v-if="showFields">
            <UiInput v-model="draft.name" dir="auto" autocomplete="off" maxlength="255" class="mb-3" :label="t('create.name')" />
            <AddressFields v-model="address" pair />
            <p v-if="!addressLooksComplete(draft.address)" class="mt-2 text-caption text-muted">{{ t('create.addressLater') }}</p>
            <button v-if="draft.addressTouched && start?.address" type="button" class="min-h-11 text-start text-caption font-medium text-indigo" @click="useAddressAgain">{{ t('inbox.orderForm.lastAddress') }}</button>
          </template>
          <div v-else-if="placing" data-order-place>
            <AddressPlace v-model="address" pair />
            <p v-if="streetLine" class="mt-2 text-caption text-muted">{{ streetLine }}</p>
          </div>
          <template v-else>
            <p class="font-medium">{{ placeLine }}</p>
            <p v-if="streetLine">{{ streetLine }}</p>
            <p v-if="from" class="mt-0.5 text-caption text-muted">{{ t('inbox.orderForm.from') }} <bdi dir="ltr">#{{ orderNo(from) }}</bdi></p>
          </template>

          <div v-if="shipping?.source === 'rate'" class="mt-2.5 flex items-center gap-2.5 rounded-control bg-surface-sunken px-3 py-2">
            <UiIcon name="truck" :size="16" class="shrink-0 text-muted" />
            <p class="min-w-0 flex-1"><span class="block">{{ place ? t('inbox.orderForm.feeTo', { to: to(place) }) : t('inbox.orderForm.fee') }}</span><span class="block text-caption text-muted">{{ [t('inbox.orderForm.fromRates'), days].filter(Boolean).join(' · ') }}</span></p>
            <bdi class="font-semibold tabular-nums">{{ shipping.fee ? money(shipping.fee) : t('inbox.orderForm.free') }}</bdi>
          </div>
          <div v-else-if="wantsFee" class="mt-2.5" :class="feeWhy ? 'rounded-control border border-warning/25 bg-warning-bg px-3 py-2.5' : ''">
            <p v-if="feeWhy" class="flex items-start gap-2 font-medium text-warning"><UiIcon name="alert" :size="16" class="mt-0.5" />{{ feeWhy }}</p>
            <UiInput v-model="draft.fee" :class="feeWhy ? 'mt-2.5' : ''" dir="ltr" inputmode="decimal" autocomplete="off" data-order-fee :label="t(feeWhy ? 'inbox.orderForm.feeOnce' : 'inbox.orderForm.fee')" :hint="t(shipping?.reason === 'no-address' ? 'inbox.orderForm.noAddress' : 'inbox.orderForm.feeZero')" :suffix="unit" :error="fee.bad ? t('create.err.money') : undefined" />
            <NuxtLink v-if="start?.rates.can_add && shipping?.reason !== 'no-address'" to="/settings/shipping" class="mt-1 flex min-h-11 items-center text-caption font-medium text-indigo hover:underline">{{ place && feeWhy ? t('inbox.orderForm.addRate', { to: to(place) }) : t('inbox.orderForm.addRates') }}</NuxtLink>
          </div>
        </UiEndPanelSection>

        <template v-if="draft.lines.length">
          <UiEndPanelSection :title="t('create.payment')" data-order-payment>
            <UiSegmented v-model="payment" :block="page" :label="t('create.payment')" :options="methods" />
            <p v-if="risk?.flagged" class="mt-2.5 flex items-start gap-2 text-caption text-danger" data-risk-estimate><UiIcon name="alert" :size="14" class="mt-0.5" />{{ t('inbox.orderForm.risky', { n: num(risk.score), line: num(risk.threshold) }) }}</p>
            <template v-if="payment === 'deposit'">
              <div class="mt-2.5 grid grid-cols-2 items-end gap-3" @focusout="leaveDeposit">
                <UiInput v-model="depositText" dir="ltr" inputmode="decimal" autocomplete="off" data-order-deposit :label="t('inbox.orderForm.depositNow')" :suffix="unit" :error="deposit.bad ? t('create.err.money') : undefined" />
                <p class="pb-2 text-end"><span class="block text-caption text-muted">{{ t('inbox.orderForm.rest') }}</span><bdi class="font-semibold tabular-nums">{{ money(sums.rest) }}</bdi></p>
              </div>
              <p v-if="depositMethod && !depositMethod.instructions" class="mt-2 flex items-start gap-2 text-caption text-warning"><UiIcon name="alert" :size="14" class="mt-0.5" />{{ t('inbox.orderForm.noInstructions') }}</p>
              <p v-else class="mt-2 text-caption text-muted">{{ t(depositMethod?.method === 'link' ? 'inbox.orderForm.depositLink' : 'inbox.orderForm.depositHint') }}</p>
            </template>
            <p v-else-if="payment === 'paid'" class="mt-2.5 text-caption text-muted">{{ t('inbox.orderForm.paidHint') }}</p>
          </UiEndPanelSection>

          <UiEndPanelSection :title="t('inbox.orderForm.summary')" data-order-summary>
            <dl class="space-y-2">
              <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('inbox.orderForm.items') }}</dt><dd><bdi class="tabular-nums">{{ money(sums.subtotal) }}</bdi></dd></div>
              <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('inbox.orderForm.fee') }}</dt><dd><bdi v-if="sums.fee !== null" class="tabular-nums">{{ money(sums.fee) }}</bdi><span v-else class="font-medium text-warning">{{ t('inbox.orderForm.unknownFee') }}</span></dd></div>
              <div class="flex items-start justify-between gap-3"><dt class="pt-2 text-muted">{{ t('orders.discount') }}</dt><dd class="w-32"><UiInput v-model="draft.discount" dir="ltr" inputmode="decimal" autocomplete="off" hide-label :label="t('orders.discount')" :suffix="unit" :error="discount.bad ? t('create.err.money') : undefined" /></dd></div>
              <div class="flex justify-between gap-3 border-t border-line pt-2 text-title font-semibold"><dt>{{ t(sums.fee === null ? 'inbox.orderForm.totalBefore' : 'order.total') }}</dt><dd data-order-total><bdi class="tabular-nums">{{ money(sums.total) }}</bdi></dd></div>
            </dl>
            <p v-if="risk && !risk.flagged" class="mt-2 text-caption text-muted" data-risk-estimate>{{ t('inbox.orderForm.riskLow', { n: num(risk.score) }) }}</p>
            <UiTextarea v-if="draft.noteOpen || draft.note" v-model="draft.note" class="mt-2.5" dir="auto" :rows="2" :maxlength="2000" :label="t('inbox.orderForm.note')" :hint="t('inbox.orderForm.noteHint')" />
            <button v-else type="button" class="mt-1 flex min-h-11 items-center gap-2 text-start font-medium text-indigo" @click="draft.noteOpen = true"><UiIcon name="note" :size="16" />{{ t('inbox.orderForm.addNote') }}</button>
          </UiEndPanelSection>
        </template>
      </div>

      <footer class="sticky bottom-0 flex shrink-0 flex-col gap-1.5 border-t border-line px-3 py-2.5" :class="page ? 'bg-surface' : 'bg-surface-page'">
        <p v-if="failed" role="alert" class="flex items-start gap-2 text-caption font-medium text-danger"><UiIcon name="alert" :size="14" class="mt-0.5" />{{ failed }}</p>
        <p v-else-if="changed" role="alert" class="flex items-start gap-2 text-caption font-medium text-warning"><UiIcon name="alert" :size="14" class="mt-0.5" />{{ t('inbox.orderForm.changed') }}</p>
        <p v-else-if="quoteFailed && draft.lines.length" role="status" class="flex items-start gap-2 text-caption text-warning"><UiIcon name="alert" :size="14" class="mt-0.5" />{{ t('inbox.orderForm.notPriced') }}</p>
        <UiButton block size="lg" :disabled="!!why && blocked !== 'typing'" :loading="sending || (action === 'deposit' && !depositMethod && !why && !quoteFailed)" data-order-send @click="submit"><UiIcon :name="action === 'save' ? 'check' : 'send'" :size="16" />{{ actionWords }}<template v-if="!why"> · <bdi>{{ actionMoney }}</bdi></template></UiButton>
        <p class="text-center text-caption text-balance" :class="why && blocked !== 'no-items' ? 'font-medium text-ink' : short ? 'font-medium text-warning' : 'text-muted'" data-order-why>{{ why ?? after }}</p>
      </footer>
    </template>
  </div>
</template>
