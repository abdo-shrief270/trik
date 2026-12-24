<script setup lang="ts">
import type { Conversation, Order } from '../composables/useInbox'
import { useAttempt, useOpsError } from '../../orders/composables/useOrderOps'
import { addressBody, addressLooksComplete, draftTotals, emptyAddress, type DraftErrors, type DraftItem } from '../../orders/utils/orders'
import { riskBands, riskLevel } from '../utils/inbox'
import { draftPrefill, emptyItem, itemsBody, validateItems } from '../../orders/utils/ops'

/**
 * "New order for this customer" (#112, W19): the end panel beside the chat (a drawer on a tablet, the whole screen
 * on a phone), started from the customer's name and their last good address (GET …/order-draft), with a refusal
 * risk estimate while the numbers are typed. The order is linked to the conversation and shows beside it at once.
 *
 *   <ChatOrderForm :conversation="conversation" @created="onCreated" @close="close" />
 */
const props = defineProps<{ conversation: Conversation; /** A phone: the form is the page. */ page?: boolean }>()
const emit = defineEmits<{ created: [Order]; close: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const explain = useOpsError()
const { currency, currencyKnown } = useWorkspaceSettings()

const name = ref('')
const items = ref<DraftItem[]>([emptyItem()])
const shipping = ref('')
const discount = ref('')
const method = ref<'cod' | 'prepaid'>('cod')
const note = ref('')
const address = ref(emptyAddress())
const prefill = ref<ReturnType<typeof draftPrefill> | null>(null)
const errors = ref<DraftErrors>({})
const tried = ref(false)
const serverError = ref('')

// The draft: asked for each time the sheet opens (the customer may have a newer address by now).
const loading = ref(false)
const loadError = ref<ApiError | null>(null)
async function load() {
  const cid = props.conversation.id
  if (!cid) return
  loading.value = true
  loadError.value = null
  try {
    const res = await call(useApi().GET('/inbox/conversations/{conversation}/order-draft', { params: { ...inWorkspace(), path: { conversation: cid } } }))
    if (props.conversation.id !== cid) return
    const p = draftPrefill(res.data)
    prefill.value = p
    name.value = p.name
    address.value = { ...p.address }
  } catch (e) {
    loadError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
name.value = props.conversation.contact?.name ?? ''
onMounted(load)

const phone = computed(() => prefill.value?.phone || props.conversation.contact?.phone || '')
const totals = computed(() => draftTotals(items.value, shipping.value, discount.value, method.value, currency.value))
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const err = (k: keyof DraftErrors) => (errors.value[k] ? t(`create.err.${errors.value[k]}`) : undefined)
watch([items, shipping, discount], () => {
  if (tried.value) errors.value = validateItems(items.value, shipping.value, discount.value, currency.value)
}, { deep: true })
const addressKept = computed(() => !!prefill.value?.hasAddress && JSON.stringify(address.value) === JSON.stringify(prefill.value.address))
const methodOptions = computed(() => [{ value: 'cod', label: t('order.cod') }, { value: 'prepaid', label: t('board.prepaid') }])

// One Idempotency-Key per attempt: a retry of the same order (a timeout, a second click) can't create it twice.
const create = useAttempt(async (key: string, body: Record<string, unknown>) => {
  const res = await call(useApi().POST('/inbox/conversations/{conversation}/orders', {
    params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { conversation: props.conversation.id! } },
    body: body as never,
  }))
  return res.data
})

async function submit() {
  if (!currencyKnown.value) return
  tried.value = true
  serverError.value = ''
  errors.value = validateItems(items.value, shipping.value, discount.value, currency.value)
  if (Object.keys(errors.value).length) {
    await nextTick()
    focusFirstInvalid(form.value ?? document)
    return
  }
  const a = addressBody(address.value)
  const hasAddress = Object.values(a).some((v) => v !== null)
  try {
    const order = await create.run({
      customer_name: name.value.trim() || null,
      items: itemsBody(items.value, currency.value),
      shipping: totals.value.shipping,
      discount: totals.value.discount,
      payment_method: method.value,
      note: note.value.trim() || null,
      ...(hasAddress ? { address: a } : {}),
    })
    if (!order) return
    toast.success(t('ops.chatOrder.done', { n: orderNo(order.number) }), { action: { label: t('orders.openPage'), onClick: () => void navigateTo(`/orders/${order.id}`) } })
    emit('created', order)
    emit('close')
  } catch (e) {
    serverError.value = explain(e)
  }
}
const form = ref<HTMLFormElement | null>(null)

// The refusal risk before the order exists (feature `risk`; needs the whole phone number). Asked once typing pauses.
const { can } = usePermissions()
const { optIn } = useFeatures()
const risk = ref<{ score: number; threshold: number; flagged: boolean } | null>(null)
const riskOn = computed(() => optIn('risk') && can('contacts.pii.view') && !!phone.value && !isMaskedPhone(phone.value))
let asked = 0
let riskTimer: ReturnType<typeof setTimeout> | undefined
watch(() => (riskOn.value && totals.value.total > 0 ? JSON.stringify([phone.value, totals.value.total, method.value, address.value]) : ''), (key) => {
  clearTimeout(riskTimer)
  const mine = ++asked
  if (!key) return void (risk.value = null)
  riskTimer = setTimeout(async () => {
    const kept = { ...lastProblem }
    try {
      const a = addressBody(address.value)
      const res = await call(useApi().POST('/risk/estimate', { params: inWorkspace(), body: { phone: phone.value, total: totals.value.total, payment_method: method.value, ...(Object.values(a).some((v) => v !== null) ? { address: a } : {}) } as never }))
      if (mine === asked) risk.value = res.data
    } catch {
      Object.assign(lastProblem, kept)
      if (mine === asked) risk.value = null // an estimate is a hint: without it the form works the same
    }
  }, 700)
})
onBeforeUnmount(() => clearTimeout(riskTimer))
const riskWords = computed(() => (risk.value ? t('inbox.orderForm.riskAbout', { n: formatNumber(risk.value.score, locale.value), level: t(`orderRisk.level.${riskLevel(risk.value.score, riskBands(risk.value.threshold))}`) }) : ''))
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <div class="flex min-h-full flex-col" data-order-form>
    <header class="sticky top-0 z-sticky flex shrink-0 items-center gap-2 border-b border-line bg-surface-page px-3 py-2.5" :class="page ? 'bg-surface' : ''">
      <UiButton v-if="page" icon="arrowStart" variant="ghost" data-view-focus="order" :label="t('inbox.orderForm.back')" @click="emit('close')" />
      <div class="min-w-0 flex-1">
        <component :is="page ? 'h1' : 'h2'" tabindex="-1" data-order-title class="truncate text-title font-semibold outline-none">{{ t('ops.chatOrder.title') }}</component>
        <p v-if="page" class="truncate text-caption text-muted"><bdi>{{ name || formatPhone(phone) }}</bdi></p>
      </div>
      <UiHelp :title="t('ops.chatOrder.title')" :text="t('help.chatOrder.body')" :href="helpUrl('order-from-chat', locale)" />
      <UiButton v-if="!page" icon="x" variant="ghost" size="sm" data-view-focus="order" :label="t('ui.close')" @click="emit('close')" />
    </header>

    <div v-if="loading" class="flex-1 space-y-3 p-3" aria-busy="true">
      <UiSkeleton class="h-24 w-full" /><UiSkeleton class="h-40 w-full" /><UiSkeleton class="h-32 w-full" />
    </div>
    <UiErrorState v-else-if="loadError" class="flex-1" compact :message="explain(loadError)" :request-id="loadError.problem.requestId" @retry="load" />

    <form v-else :id="formId" ref="form" class="flex flex-1 flex-col gap-2.5 p-3" novalidate @submit.prevent="submit">
      <UiEndPanelSection :title="t('inbox.customer')">
        <UiInput v-model="name" dir="auto" autocomplete="off" :label="t('create.name')" />
        <p class="mt-2 text-caption text-muted">{{ t('create.phone') }}: <bdi class="font-semibold text-ink" dir="ltr">{{ formatPhone(phone) }}</bdi></p>
      </UiEndPanelSection>

      <UiEndPanelSection :title="t('orders.items')">
        <OrderItemsEditor v-model="items" :errors="errors" narrow />
      </UiEndPanelSection>

      <UiEndPanelSection :title="t('create.payment')">
        <UiSegmented v-model="method" block :label="t('create.payment')" :options="methodOptions" />
        <div class="mt-2.5 grid grid-cols-2 gap-2">
          <UiInput v-model="shipping" dir="ltr" inputmode="decimal" :disabled="!currencyKnown" :label="t('orders.shipping')" :error="err('shipping')" />
          <UiInput v-model="discount" dir="ltr" inputmode="decimal" :disabled="!currencyKnown" :label="t('orders.discount')" :error="err('discount')" />
        </div>
        <dl class="mt-2.5 space-y-1">
          <div class="flex justify-between"><dt class="text-muted">{{ t('orders.subtotal') }}</dt><dd class="tabular-nums"><bdi>{{ money(totals.subtotal) }}</bdi></dd></div>
          <div class="flex justify-between font-semibold"><dt>{{ t('order.total') }}<template v-if="method === 'cod'"> · {{ t('order.cod') }}</template></dt><dd class="tabular-nums"><bdi>{{ money(totals.total) }}</bdi></dd></div>
        </dl>
      </UiEndPanelSection>

      <UiEndPanelSection :title="`${t('order.address')} ${t('create.optional')}`">
        <template v-if="prefill && prefill.confidence !== null && addressKept" #end><UiChip tone="mute">{{ t('inbox.delivery.confidence', { n: formatNumber(prefill.confidence, locale) }) }}</UiChip></template>
        <p v-if="prefill?.source && addressKept" class="mb-2.5 text-caption text-muted">
          {{ prefill.source === 'fixed' ? t('ops.chatOrder.addressFixed') : t('ops.chatOrder.addressPrevious') }}
          <template v-if="prefill.orderNumber"> {{ t('ops.chatOrder.fromOrder') }} <bdi dir="ltr">#{{ orderNo(prefill.orderNumber) }}</bdi>.</template>
        </p>
        <AddressFields v-model="address" />
        <p v-if="tried && !addressLooksComplete(address)" class="mt-2 text-caption text-warning">{{ t('create.addressLater') }}</p>
      </UiEndPanelSection>

      <UiTextarea v-model="note" :label="t('orders.note')" :rows="2" :maxlength="2000" dir="auto" />

      <UiAlert v-if="serverError" tone="danger" live="assertive">{{ serverError }}</UiAlert>
      <UiAlert v-else-if="tried && Object.keys(errors).length" tone="danger" live="assertive">{{ t('create.fixErrors') }}</UiAlert>
    </form>

    <footer v-if="!loading && !loadError" class="sticky bottom-0 flex shrink-0 flex-wrap items-center gap-2 border-t border-line bg-surface-page px-3 py-2.5">
      <p v-if="risk" class="min-w-0 flex-1 text-caption max-md:basis-full" :class="risk.flagged ? 'text-danger' : 'text-muted'" :title="t('inbox.orderForm.riskHint')" data-risk-estimate>{{ riskWords }}<template v-if="risk.flagged"> · {{ t('inbox.orderForm.riskOver', { n: risk.threshold }) }}</template></p>
      <UiButton variant="secondary" :size="page ? 'lg' : 'sm'" class="ms-auto" :disabled="create.busy.value" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" :size="page ? 'lg' : 'sm'" class="max-md:flex-1" :disabled="!currencyKnown" :loading="create.busy.value">{{ t('create.submit') }}</UiButton>
    </footer>
  </div>
</template>
