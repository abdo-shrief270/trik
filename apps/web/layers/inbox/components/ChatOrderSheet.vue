<script setup lang="ts">
import type { Conversation, Order } from '../composables/useInbox'
import { useAttempt, useOpsError } from '../../orders/composables/useOrderOps'
import { addressBody, addressLooksComplete, draftTotals, emptyAddress, type DraftErrors, type DraftItem } from '../../orders/utils/orders'
import { draftPrefill, emptyItem, itemsBody, validateItems } from '../../orders/utils/ops'

/**
 * "Create order" in a conversation (#112): a drawer (a bottom sheet on phones) with the order form, started from
 * the customer's name and their last good address (GET …/order-draft). The order is linked to the conversation and
 * shows on the order card at once.
 *
 *   <ChatOrderSheet v-model="creating" :conversation="conversation" @created="onCreated" />
 */
const props = defineProps<{ conversation: Conversation }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ created: [Order] }>()
const { t, locale } = useI18n()
const toast = useToast()
const explain = useOpsError()
const { currency } = useWorkspaceSettings()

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
watch(open, (isOpen) => {
  if (!isOpen) return
  name.value = props.conversation.contact?.name ?? ''
  items.value = [emptyItem()]
  shipping.value = ''
  discount.value = ''
  method.value = 'cod'
  note.value = ''
  address.value = emptyAddress()
  prefill.value = null
  errors.value = {}
  tried.value = false
  serverError.value = ''
  void load()
})
watch(() => props.conversation.id, () => (open.value = false))

const phone = computed(() => prefill.value?.phone || props.conversation.contact?.phone || '')
const totals = computed(() => draftTotals(items.value, shipping.value, discount.value, method.value))
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const err = (k: keyof DraftErrors) => (errors.value[k] ? t(`create.err.${errors.value[k]}`) : undefined)
watch([items, shipping, discount], () => {
  if (tried.value) errors.value = validateItems(items.value, shipping.value, discount.value)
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
  tried.value = true
  serverError.value = ''
  errors.value = validateItems(items.value, shipping.value, discount.value)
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
      items: itemsBody(items.value),
      shipping: totals.value.shipping,
      discount: totals.value.discount,
      payment_method: method.value,
      note: note.value.trim() || null,
      ...(hasAddress ? { address: a } : {}),
    })
    if (!order) return
    open.value = false
    toast.success(t('ops.chatOrder.done', { n: orderNo(order.number) }), { action: { label: t('orders.openPage'), onClick: () => void navigateTo(`/orders/${order.id}`) } })
    emit('created', order)
  } catch (e) {
    serverError.value = explain(e)
  }
}
const form = ref<HTMLFormElement | null>(null)
</script>

<template>
  <UiSheet v-model="open" :title="t('ops.chatOrder.title')">
    <div v-if="loading" class="space-y-4" aria-busy="true">
      <UiSkeleton class="h-16 w-full" /><UiSkeleton class="h-40 w-full" /><UiSkeleton class="h-32 w-full" />
    </div>
    <UiErrorState v-else-if="loadError" compact :message="explain(loadError)" :request-id="loadError.problem.requestId" @retry="load" />

    <form v-else id="chat-order-form" ref="form" class="space-y-6" novalidate @submit.prevent="submit">
      <p class="text-body text-muted">{{ t('ops.chatOrder.sub') }} <UiHelp :title="t('ops.chatOrder.title')" :text="t('help.chatOrder.body')" :href="helpUrl('order-from-chat', locale)" /></p>

      <section class="space-y-3" :aria-label="t('inbox.customer')">
        <h3 class="font-bold">{{ t('inbox.customer') }}</h3>
        <UiInput v-model="name" dir="auto" autocomplete="off" :label="t('create.name')" />
        <p class="text-sm text-muted">{{ t('create.phone') }}: <span class="inline-block font-semibold text-ink" dir="ltr">{{ formatPhone(phone) }}</span></p>
      </section>

      <section class="space-y-3" :aria-label="t('orders.items')">
        <h3 class="font-bold">{{ t('orders.items') }}</h3>
        <OrderItemsEditor v-model="items" :errors="errors" narrow />
      </section>

      <section class="space-y-3" :aria-label="t('create.payment')">
        <h3 class="font-bold">{{ t('create.payment') }}</h3>
        <UiSegmented v-model="method" :label="t('create.payment')" :options="methodOptions" />
        <div class="grid grid-cols-2 gap-3">
          <UiInput v-model="shipping" dir="ltr" inputmode="decimal" :label="t('orders.shipping')" :error="err('shipping')" />
          <UiInput v-model="discount" dir="ltr" inputmode="decimal" :label="t('orders.discount')" :error="err('discount')" />
        </div>
        <dl class="space-y-1 rounded-control bg-paper px-4 py-3 text-body">
          <div class="flex justify-between"><dt class="text-muted">{{ t('orders.subtotal') }}</dt><dd class="tabular-nums"><bdi>{{ money(totals.subtotal) }}</bdi></dd></div>
          <div class="flex justify-between font-bold"><dt>{{ t('order.total') }}</dt><dd class="tabular-nums"><bdi>{{ money(totals.total) }}</bdi></dd></div>
          <div class="flex justify-between"><dt class="text-muted">{{ t('order.cod') }}</dt><dd class="tabular-nums"><bdi>{{ money(totals.cod) }}</bdi></dd></div>
        </dl>
      </section>

      <section class="space-y-3" :aria-label="t('order.address')">
        <h3 class="font-bold">{{ t('order.address') }} <span class="text-sm font-normal text-muted">{{ t('create.optional') }}</span></h3>
        <UiAlert v-if="prefill?.source && addressKept" tone="info">
          {{ prefill.source === 'fixed' ? t('ops.chatOrder.addressFixed') : t('ops.chatOrder.addressPrevious') }}
          <template v-if="prefill.orderNumber"> {{ t('ops.chatOrder.fromOrder') }} <bdi dir="ltr">#{{ orderNo(prefill.orderNumber) }}</bdi>.</template>
          <template v-if="prefill.confidence !== null"> {{ t('ops.chatOrder.confidence', { n: prefill.confidence }) }}</template>
        </UiAlert>
        <AddressFields v-model="address" />
        <p v-if="tried && !addressLooksComplete(address)" class="text-sm text-warning">{{ t('create.addressLater') }}</p>
      </section>

      <UiTextarea v-model="note" :label="t('orders.note')" :rows="2" :maxlength="2000" dir="auto" />

      <UiAlert v-if="serverError" tone="danger" live="assertive">{{ serverError }}</UiAlert>
      <UiAlert v-else-if="tried && Object.keys(errors).length" tone="danger" live="assertive">{{ t('create.fixErrors') }}</UiAlert>
    </form>

    <template v-if="!loading && !loadError" #footer>
      <UiButton variant="secondary" :disabled="create.busy.value" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="chat-order-form" :loading="create.busy.value">{{ t('create.submit') }}</UiButton>
    </template>
  </UiSheet>
</template>
