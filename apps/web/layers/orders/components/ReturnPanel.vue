<script setup lang="ts">
import type { components } from '~/types/api'
import { returnActions, returnSteps, returnTone, type ReturnAction } from '../utils/returns'

/**
 * One return or exchange beside the list (W9): what the customer wants and why, the decision (or the next thing to
 * do with it), and the steps on its way. The API moves it one step at a time and refuses anything else (409): then
 * the panel shows where it stands now.
 */
type Order = components['schemas']['Order']
type Return = components['schemas']['ReturnRequest']
const props = defineProps<{ item: Return; order: Order | null | undefined; canManage: boolean }>()
const emit = defineEmits<{ close: []; changed: [Return | null] }>()
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const explain = useReturnError()
const { currency } = useWorkspaceSettings()

const note = ref('')
const noteMissing = ref(false)
const busy = ref<ReturnAction | null>(null)
const resolving = ref(false)
watch(() => props.item.id, () => { note.value = ''; noteMissing.value = false; resolving.value = false })
const actions = computed(() => (props.canManage ? returnActions(props.item.status) : []))
const deciding = computed(() => props.item.status === 'requested')
const steps = computed(() => returnSteps(props.item.status))
const money = (amount?: number) => formatMoney({ amount: amount ?? 0, currency: props.order?.total?.currency ?? currency.value }, locale.value)

async function act(action: ReturnAction) {
  if (busy.value) return
  if (action === 'resolve') return void (resolving.value = true)
  noteMissing.value = action === 'reject' && !note.value.trim()
  if (noteMissing.value) return void nextTick(() => document.querySelector<HTMLElement>('#return-note textarea')?.focus())
  if (action === 'cancel' && !(await confirm({ title: t('returns.cancelAsk.title'), body: t('returns.cancelAsk.body'), confirmLabel: t('returns.act.cancel'), cancelLabel: t('returns.cancelAsk.keep'), tone: 'danger' }))) return
  busy.value = action
  const params = { ...inWorkspace(), path: { return: props.item.id } }
  const words = note.value.trim()
  try {
    const res = action === 'approve' ? await call(useApi().POST('/returns/{return}/approve', { params, body: { note: words || null } }))
      : action === 'reject' ? await call(useApi().POST('/returns/{return}/reject', { params, body: { note: words } }))
      : action === 'cancel' ? await call(useApi().POST('/returns/{return}/cancel', { params }))
      : action === 'pickup' ? await call(useApi().POST('/returns/{return}/pickup', { params, body: {} }))
      : await call(useApi().POST('/returns/{return}/receive', { params }))
    toast.success(t(`returns.done.${action}`))
    note.value = ''
    emit('changed', res.data ?? null)
  } catch (e) {
    toast.error(explain(e))
    // It moved on meanwhile (a teammate, the courier): show where it stands.
    if (e instanceof ApiError && e.status === 409) emit('changed', null)
  } finally {
    busy.value = null
  }
}
function settled(r: Return | null) {
  toast.success(t('returns.done.resolve'))
  emit('changed', r)
}
const stepDot = { done: 'border-success bg-success-bg text-success', current: 'border-indigo bg-indigo-soft text-indigo', next: 'border-line-strong bg-surface', stopped: 'border-danger bg-danger-bg text-danger' } as const
const stepAt = (id: string) => ({ requested: props.item.created_at, decision: props.item.decided_at, received: props.item.received_at, settled: props.item.resolved_at } as Record<string, string | null | undefined>)[id]
</script>

<template>
  <UiEndPanel :title="t('returns.panel.title', { kind: t(`returns.kind.${item.kind}`), n: orderNo(order?.number ?? '') || '…' })" @close="emit('close')">
    <template #avatar><UiAvatar :id="order?.contact_id ?? item.order_id" :name="order?.customer?.name || '?'" size="md" /></template>
    <template #subtitle>
      <bdi v-if="order?.customer">{{ order.customer.name || formatPhone(order.customer.phone) }}</bdi><template v-if="order?.customer"> · </template><NuxtLink :to="`/orders/${item.order_id}`" class="font-medium text-indigo hover:underline">{{ t('board.panel.page') }}</NuxtLink>
    </template>
    <template #actions><UiButton v-if="order?.conversation_id" icon="chat" :label="t('board.openChat')" variant="ghost" size="sm" :to="{ path: '/inbox', query: { c: order.conversation_id } }" /></template>

    <UiEndPanelSection :title="t('returns.panel.wants')">
      <template #end><UiChip :tone="returnTone(item.status)">{{ t(`returns.status.${item.status}`) }}</UiChip></template>
      <ul class="space-y-1">
        <li v-for="(i, n) in item.items" :key="n" class="flex justify-between gap-3"><bdi class="min-w-0 break-words font-medium">{{ i.title }}</bdi><bdi dir="ltr" class="shrink-0 text-muted">×{{ i.quantity ?? 1 }}</bdi></li>
      </ul>
      <dl class="mt-2 space-y-1">
        <div class="flex justify-between gap-3"><dt class="text-muted">{{ t('returns.panel.reason') }}</dt><dd>{{ t(`returns.reason.${item.reason_code}`) }}</dd></div>
        <div v-if="order" class="flex justify-between gap-3"><dt class="text-muted">{{ t('returns.panel.paid') }}</dt><dd><bdi>{{ formatMoney(order.total, locale) }}</bdi></dd></div>
      </dl>
      <blockquote v-if="item.reason" class="mt-2 rounded-control bg-surface-sunken px-2.5 py-1.5 text-caption break-words whitespace-pre-line" dir="auto">{{ item.reason }}</blockquote>
      <template v-if="item.photos?.length">
        <p class="mt-2.5 mb-1.5 text-caption text-muted">{{ t('returns.panel.photos') }}</p>
        <ReturnPhotos :return-id="item.id" :photos="item.photos" />
      </template>
      <p class="mt-2 text-caption text-muted">{{ [order?.delivered_at ? t('returns.panel.delivered', { at: formatDate(order.delivered_at, locale) }) : '', t('returns.panel.asked', { at: formatDateTime(item.created_at, locale) })].filter(Boolean).join(' · ') }}</p>
    </UiEndPanelSection>

    <UiEndPanelSection v-if="actions.length" :title="t('returns.panel.decide')">
      <div v-if="deciding" id="return-note" class="mb-2.5"><UiTextarea v-model="note" dir="auto" :rows="2" :maxlength="500" :label="t('returns.panel.note')" :hint="t('returns.panel.noteHint')" :error="noteMissing ? t('returns.panel.noteNeeded') : undefined" /></div>
      <div class="flex flex-wrap gap-2">
        <UiButton v-for="(a, n) in actions" :key="a" size="sm" :variant="n === 0 ? 'primary' : a === 'reject' ? 'danger-quiet' : a === 'cancel' ? 'ghost' : 'secondary'" :loading="busy === a" :disabled="!!busy" @click="act(a)">{{ t(`returns.act.${a}`) }}</UiButton>
      </div>
    </UiEndPanelSection>
    <p v-else-if="!canManage" class="px-1 text-caption text-muted">{{ t('returns.panel.readOnly') }}</p>

    <UiEndPanelSection :title="t('returns.panel.next')">
      <ol class="space-y-2.5">
        <li v-for="s in steps" :key="s.id" class="flex gap-2.5" :aria-current="s.state === 'current' ? 'step' : undefined">
          <span class="mt-0.5 grid size-4 shrink-0 place-items-center rounded-pill border" :class="stepDot[s.state]" aria-hidden="true"><UiIcon v-if="s.state === 'done' || s.state === 'stopped'" :name="s.state === 'done' ? 'check' : 'x'" :size="10" /></span>
          <span>
            <span class="block" :class="s.state === 'current' ? 'font-semibold' : s.state === 'next' ? 'text-muted' : ''">{{ t(`returns.step.${s.id}`) }}<span class="sr-only"> · {{ t(`returns.stepState.${s.state}`) }}</span></span>
            <span v-if="stepAt(s.id)" class="block text-caption text-muted">{{ formatDateTime(stepAt(s.id), locale) }}</span>
            <span v-if="s.id === 'pickup' && item.pickup" class="block text-caption text-muted"><bdi>{{ [item.pickup.provider, item.pickup.tracking_number].filter(Boolean).join(' · ') }}</bdi></span>
          </span>
        </li>
      </ol>
      <p v-if="item.refund" class="mt-2.5"><bdi>{{ t('returns.panel.refunded', { amount: money(item.refund.amount), method: t(`returns.method.${item.refund.method ?? 'cash'}`) }) }}</bdi></p>
      <NuxtLink v-if="item.exchange_order_id" :to="`/orders/${item.exchange_order_id}`" class="mt-2.5 inline-block font-medium text-indigo hover:underline">{{ t('returns.panel.exchangeOrder') }}</NuxtLink>
      <p v-if="item.decision_note" class="mt-2.5 text-caption text-muted">{{ t('returns.panel.decisionNote') }}: <bdi class="break-words">{{ item.decision_note }}</bdi></p>
    </UiEndPanelSection>
    <ReturnResolveDialog v-model="resolving" :item="item" :order="order" @settled="settled" />
  </UiEndPanel>
</template>
