<script setup lang="ts">
import type { components } from '~/types/api'
import { useChangeRequests, useOpsError } from '../composables/useOrderOps'
import { draftTotals, type DraftErrors, type DraftItem } from '../utils/orders'
import { approveBody, changeDraft, changeKind, changeStatus, changeTone, isOpenChange, itemsOf, minorToText, validateItems } from '../utils/ops'

type Order = components['schemas']['Order']

/**
 * What the customer asked to change over WhatsApp (#111), on the order page and in the board drawer: their words,
 * the proposed items, an editor to set the order's new items, "Approve" (applies them and, by default, tells the
 * customer) or "Reject" with a reason, and the earlier requests. Renders nothing for an order that never had one.
 *
 *   <ChangeRequestCard :order="order" :can-update="can('orders.orders.update')" :can-reply="can('inbox.conversations.reply')" @changed="refresh()" />
 */
const props = withDefaults(defineProps<{ order: Order; canUpdate: boolean; canReply: boolean; narrow?: boolean; level?: 2 | 3 }>(), { narrow: false, level: 2 })
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const explain = useOpsError()

const orderId = computed(() => props.order.id)
const requests = useChangeRequests(orderId)
const open = computed(() => (isOpenChange(props.order.change_request) ? props.order.change_request! : requests.list.value.find(isOpenChange) ?? null))
const history = computed(() => requests.list.value.filter((r) => r.id !== open.value?.id))
const kind = computed(() => changeKind(open.value?.kind))
const proposed = computed(() => itemsOf(open.value?.proposed))
const currency = computed(() => props.order.total?.currency)
const money = (amount: number | null | undefined) => formatMoney({ amount: amount ?? 0, currency: currency.value }, locale.value)

// The editor starts from the customer's proposal (or the order's items) and is rebuilt when another request opens.
const items = ref<DraftItem[]>([])
const shipping = ref('')
const discount = ref('')
const notify = ref(true)
const editing = ref(false)
const errors = ref<DraftErrors>({})
const tried = ref(false)
let initial = ''
let fromProposal = false
function reset() {
  const draft = changeDraft(open.value, props.order.items, currency.value)
  items.value = draft.items
  fromProposal = draft.fromProposal
  initial = JSON.stringify(draft.items)
  shipping.value = minorToText(props.order.shipping?.amount, currency.value)
  discount.value = minorToText(props.order.discount?.amount, currency.value)
  editing.value = kind.value === 'items' && !proposed.value
  notify.value = props.canReply
  errors.value = {}
  tried.value = false
  rejecting.value = false
  reason.value = ''
}
const rejecting = ref(false)
const reason = ref('')
watch(() => [open.value?.id, props.canReply] as const, reset, { immediate: true })

const touched = computed(() => editing.value && JSON.stringify(items.value) !== initial)
const totals = computed(() => draftTotals(items.value, shipping.value, discount.value, props.order.payment_method === 'prepaid' ? 'prepaid' : 'cod', currency.value))
watch([items, shipping, discount], () => {
  if (tried.value) errors.value = validateItems(items.value, shipping.value, discount.value, currency.value)
}, { deep: true })
const err = (k: keyof DraftErrors) => (errors.value[k] ? t(`create.err.${errors.value[k]}`) : undefined)

async function decided(done: string) {
  toast.success(done)
  emit('changed')
  await requests.load()
}
function failed(e: unknown) {
  toast.error(explain(e))
  // Someone else decided it, or the order moved on: show where things stand now.
  if (e instanceof ApiError && e.status === 409) {
    emit('changed')
    void requests.load()
  }
}

async function approve() {
  const request = open.value
  if (!request?.id) return
  tried.value = true
  const sendsItems = editing.value
  errors.value = sendsItems ? validateItems(items.value, shipping.value, discount.value, currency.value) : validateItems([], shipping.value, discount.value, currency.value)
  if (!sendsItems) delete errors.value.items
  if (Object.keys(errors.value).length) return
  const body = approveBody({
    items: items.value, touched: touched.value, fromProposal, kind: request.kind,
    shipping: shipping.value === minorToText(props.order.shipping?.amount, currency.value) ? '' : shipping.value || '0',
    discount: discount.value === minorToText(props.order.discount?.amount, currency.value) ? '' : discount.value || '0',
    notify: notify.value && props.canReply,
  }, currency.value)
  try {
    const res = await requests.approve.run(request.id, body)
    if (res !== undefined) await decided(t(body.notify ? 'ops.change.approvedNotified' : 'ops.change.approved'))
  } catch (e) {
    failed(e)
  }
}

async function reject() {
  const request = open.value
  if (!request?.id) return
  try {
    const res = await requests.reject.run(request.id, reason.value)
    if (res !== undefined) await decided(t('ops.change.rejected'))
  } catch (e) {
    failed(e)
  }
}

const busy = computed(() => requests.approve.busy.value || requests.reject.busy.value)
const whenAt = useWhen()
const when = (iso?: string | null) => whenAt(iso, true)
const statusName = (s: unknown) => t(`ops.change.status.${changeStatus(s) ?? 'other'}`)
</script>

<template>
  <section v-if="open || history.length" :aria-label="t('ops.change.title')">
    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
      <component :is="level === 2 ? 'h2' : 'h3'" class="flex items-center gap-1" :class="level === 2 ? 'text-title font-semibold' : 'font-semibold'">
        {{ t('ops.change.title') }}
        <UiHelp :title="t('ops.change.title')" :text="t('help.changeRequest.body')" :href="helpUrl('change-requests', locale)" />
      </component>
      <UiBadge v-if="open" :tone="changeTone(open.status)">{{ statusName(open.status) }}</UiBadge>
    </div>

    <template v-if="open">
      <p class="mt-3 text-caption text-muted">{{ t(`ops.change.kind.${kind}`) }} · <time :datetime="open.created_at">{{ when(open.created_at) }}</time></p>
      <blockquote v-if="open.customer_text" class="mt-3 rounded-control bg-surface-sunken px-3 py-2.5 text-body">
        <p class="text-caption font-semibold text-muted">{{ t('ops.change.customerSaid') }}</p>
        <p class="mt-1 whitespace-pre-line break-words" dir="auto">{{ open.customer_text }}</p>
      </blockquote>
      <p v-else-if="open.status === 'collecting'" class="mt-3 rounded-control bg-surface-sunken px-3 py-2.5 text-body text-muted">{{ t('ops.change.collecting') }}</p>

      <div v-if="proposed" class="mt-4">
        <p class="text-caption font-semibold text-muted">{{ t('ops.change.proposed') }}</p>
        <ul class="mt-2 space-y-1.5 text-body">
          <li v-for="(i, n) in proposed" :key="n" class="flex items-start justify-between gap-3">
            <span class="min-w-0"><bdi class="font-medium">{{ i.title }}</bdi><span class="text-muted"><template v-if="i.variant"> · <bdi>{{ i.variant }}</bdi></template> · <bdi dir="ltr">×{{ i.quantity ?? 1 }}</bdi></span></span>
            <bdi v-if="typeof i.unit_price === 'number'" class="shrink-0 tabular-nums">{{ money(i.unit_price * (i.quantity ?? 1)) }}</bdi>
          </li>
        </ul>
      </div>

      <UiAlert v-if="kind === 'address'" tone="info" class="mt-4">{{ t('ops.change.addressNote') }}</UiAlert>

      <form v-if="canUpdate" class="mt-4 space-y-4" novalidate @submit.prevent="approve">
        <template v-if="editing">
          <p class="text-caption font-semibold text-muted">{{ t('ops.change.newItems') }}</p>
          <OrderItemsEditor v-model="items" :currency="currency" :errors="errors" :narrow="narrow" :disabled="busy" />
          <div class="grid grid-cols-2 gap-3">
            <UiInput v-model="shipping" dir="ltr" inputmode="decimal" :disabled="busy" :label="t('orders.shipping')" :error="err('shipping')" />
            <UiInput v-model="discount" dir="ltr" inputmode="decimal" :disabled="busy" :label="t('orders.discount')" :error="err('discount')" />
          </div>
        </template>
        <UiButton v-else variant="secondary" size="sm" @click="editing = true"><UiIcon name="rules" :size="15" />{{ t('ops.change.editItems') }}</UiButton>
        <dl v-if="editing || proposed" class="space-y-1 rounded-control bg-surface-sunken px-3 py-2.5 text-body">
          <div class="flex justify-between"><dt class="text-muted">{{ t('ops.change.oldTotal') }}</dt><dd class="tabular-nums"><bdi>{{ money(order.total?.amount) }}</bdi></dd></div>
          <div class="flex justify-between font-semibold"><dt>{{ t('ops.change.newTotal') }}</dt><dd class="tabular-nums"><bdi>{{ money(totals.total) }}</bdi></dd></div>
        </dl>

        <UiSwitch v-model="notify" :label="t('ops.change.notify')" :description="canReply ? t('ops.change.notifyHint') : t('ops.change.notifyDenied')" :disabled="!canReply || busy" />

        <p v-if="tried && Object.keys(errors).length" role="alert" class="text-caption text-danger">{{ t('create.fixErrors') }}</p>

        <div v-if="rejecting" class="space-y-3 rounded-control border border-line p-4">
          <UiTextarea v-model="reason" :label="t('ops.change.reason')" :hint="t('ops.change.reasonHint')" :maxlength="500" :rows="2" dir="auto" />
          <div class="flex flex-wrap justify-end gap-2">
            <UiButton variant="ghost" size="sm" :disabled="busy" @click="rejecting = false">{{ t('ops.change.keepOpen') }}</UiButton>
            <UiButton variant="danger" size="sm" :loading="requests.reject.busy.value" :disabled="busy" @click="reject">{{ t('ops.change.rejectYes') }}</UiButton>
          </div>
        </div>
        <div v-else class="flex flex-wrap gap-2 max-sm:[&>*]:flex-1">
          <UiButton type="submit" :loading="requests.approve.busy.value" :disabled="busy"><UiIcon name="check" :size="16" />{{ t(notify && canReply ? 'ops.change.approveNotify' : 'ops.change.approve') }}</UiButton>
          <UiButton variant="secondary" class="!text-danger" :disabled="busy" @click="rejecting = true">{{ t('ops.change.reject') }}</UiButton>
        </div>
      </form>
      <p v-else class="mt-4 rounded-control bg-surface-sunken px-3 py-2.5 text-body text-muted">{{ t('ops.change.readOnly') }}</p>
    </template>

    <!-- Earlier requests -->
    <div v-if="history.length" :class="open ? 'mt-6 border-t border-line pt-4' : 'mt-3'">
      <component :is="level === 2 ? 'h3' : 'h4'" class="text-caption font-semibold text-muted">{{ t('ops.change.history') }}</component>
      <ul class="mt-3 space-y-3">
        <li v-for="r in history" :key="r.id" class="text-body">
          <div class="flex flex-wrap items-center gap-2">
            <UiBadge :tone="changeTone(r.status)">{{ statusName(r.status) }}</UiBadge>
            <span class="text-caption text-muted">{{ t(`ops.change.kind.${changeKind(r.kind)}`) }} · <time :datetime="r.decided_at ?? r.created_at">{{ when(r.decided_at ?? r.created_at) }}</time></span>
          </div>
          <p v-if="r.customer_text" class="mt-1 break-words" dir="auto">{{ r.customer_text }}</p>
          <p v-if="r.reason" class="mt-1 text-caption text-muted">{{ t('ops.change.reason') }}: <bdi>{{ r.reason }}</bdi></p>
        </li>
      </ul>
    </div>
  </section>
</template>
