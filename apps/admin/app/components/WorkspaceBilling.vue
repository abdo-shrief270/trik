<script setup lang="ts">
import type { ActionField, ActionInput } from './ActionDialog.vue'

/**
 * A workspace's billing (#149–#152, #292, #371): the subscription, this period's usage, invoices, payments and the
 * credit ledger, for anyone with `platform.workspaces.view`. The three money actions (extend the trial, grant
 * credit, apply a code) need `platform.billing.manage`, a reason and a fresh code: ActionDialog and adminCall do
 * that part, as for every other HQ action.
 */
const props = defineProps<{ workspaceId: string }>()
const { t, te, locale } = useI18n()
const session = useAdminSession()
const toast = useToast()
const api = useAdminApi()

const data = ref<AdminBilling | null>(null)
const failed = ref(false)
const loading = ref(true)
async function load() {
  loading.value = true
  failed.value = false
  try {
    data.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/billing', { params: { path: { workspace: props.workspaceId } } }))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const sub = computed(() => data.value?.subscription ?? null)
const currency = computed(() => sub.value?.plan.currency ?? data.value?.invoices[0]?.currency ?? 'EGP')
const egp = (v: number | null | undefined, c?: string) => hqMoney(v, locale.value, c ?? currency.value)
const n = (v: number | null | undefined) => formatNumber(v ?? 0, locale.value)
const day = (iso?: string | null) => (iso ? formatDate(iso, locale.value, 'medium', 'Africa/Cairo') : '–')
const when = (iso?: string | null) => (iso ? dateTime(iso, locale.value) : '–')
const mayManage = computed(() => session.can('platform.billing.manage'))
const explain = (p: ApiProblem) => { const key = hqBillingErrorKey(p); return key ? t(key) : null }

type Dialog = { title: string; description: string; fields: ActionField; run: (input: ActionInput) => Promise<void> }
const dialog = ref<Dialog | null>(null)
const path = computed(() => ({ path: { workspace: props.workspaceId } }))

function extendTrial() {
  dialog.value = {
    title: t('billing.actions.extendTrial'),
    description: t(sub.value?.status === 'expired' ? 'billing.actions.reopenTrialHint' : 'billing.actions.extendTrialHint'),
    fields: { value: { label: t('billing.actions.days'), hint: t('billing.actions.daysHint'), inputmode: 'numeric', valid: (v) => parseTrialDays(v) !== null, invalid: t('billing.actions.daysInvalid') } },
    run: async ({ reason, value }) => {
      const days = parseTrialDays(value ?? '')
      if (days === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/trial', { params: path.value, body: { days, reason } }))).data
      toast.success(t('billing.actions.done.trial', { n: n(days) }))
    },
  }
}
function grantCredit() {
  dialog.value = {
    title: t('billing.actions.grantCredit'),
    description: t('billing.actions.grantCreditHint'),
    fields: { value: { label: t('billing.actions.amount'), hint: t('billing.actions.amountHint'), suffix: 'EGP', inputmode: 'decimal', valid: (v) => parseCredit(v) !== null, invalid: t('billing.actions.amountInvalid') } },
    run: async ({ reason, value }) => {
      // whole piastres, parsed from the text: never a float
      const amount = parseCredit(value ?? '')
      if (amount === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/credits', { params: path.value, body: { amount, reason } }))).data
      toast.success(t('billing.actions.done.credit', { amount: egp(amount) }))
    },
  }
}
function applyCoupon() {
  dialog.value = {
    title: t('billing.actions.applyCoupon'),
    description: t('billing.actions.applyCouponHint'),
    fields: { value: { label: t('billing.actions.code'), hint: t('billing.actions.codeHint'), inputmode: 'text', valid: (v) => parseCode(v) !== null, invalid: t('billing.actions.codeInvalid') } },
    run: async ({ reason, value }) => {
      const code = parseCode(value ?? '')
      if (code === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/coupon', { params: path.value, body: { code, reason } }))).data
      toast.success(t('billing.actions.done.coupon', { code }))
    },
  }
}

const label = (group: string, value: string) => (te(`billing.${group}.${value}`) ? t(`billing.${group}.${value}`) : value)
const invoiceColumns = computed<HqColumn[]>(() => [
  { id: 'number', label: t('billing.invoice.number'), primary: true },
  { id: 'status', label: t('billing.invoice.status') },
  { id: 'kind', label: t('billing.invoice.kindLabel') },
  { id: 'issued_at', label: t('billing.invoice.issued'), class: 'text-muted' },
  { id: 'total', label: t('billing.invoice.total'), numeric: true },
  { id: 'amount_due', label: t('billing.invoice.due'), numeric: true },
])
const paymentColumns = computed<HqColumn[]>(() => [
  { id: 'created_at', label: t('billing.payment.when'), primary: true },
  { id: 'status', label: t('billing.payment.status') },
  { id: 'method', label: t('billing.payment.method') },
  { id: 'amount', label: t('billing.payment.amount'), numeric: true },
])
const creditColumns = computed<HqColumn[]>(() => [
  { id: 'created_at', label: t('billing.entry.when'), primary: true },
  { id: 'amount', label: t('billing.entry.amount'), numeric: true },
  { id: 'reason', label: t('billing.entry.reason') },
  { id: 'created_by', label: t('billing.entry.by'), class: 'text-muted' },
])
</script>

<template>
  <UiCard v-if="failed && !data"><UiErrorState compact :message="t('billing.failed')" :retrying="loading" @retry="load" /></UiCard>
  <div v-else-if="!data" class="flex flex-col gap-4" aria-busy="true"><UiSkeleton class="h-48 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
  <div v-else class="flex flex-col gap-4">
    <div class="grid gap-4 lg:grid-cols-3">
      <UiCard :title="t('billing.subscription')" class="lg:col-span-2">
        <template v-if="sub" #actions>
          <UiBadge :tone="subscriptionTone(sub.status)">{{ label('status', sub.status) }}</UiBadge>
          <UiBadge v-if="sub.access.state === 'limited'" tone="warning">{{ t('billing.limited') }}</UiBadge>
        </template>
        <UiEmptyState v-if="!sub" compact icon="info" :title="t('billing.none')" :body="t('billing.noneBody')" />
        <dl v-else class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
          <div><dt class="text-caption text-muted">{{ t('billing.plan') }}</dt><dd><bdi class="font-semibold">{{ sub.plan.name }}</bdi> · {{ label('interval', sub.interval) }}<span v-if="sub.status === 'trialing' && !sub.plan_chosen" class="text-muted"> · {{ t('billing.notChosen') }}</span></dd></div>
          <div><dt class="text-caption text-muted">{{ t('billing.period') }}</dt><dd><bdi>{{ day(sub.period.start) }} – {{ day(sub.period.end) }}</bdi></dd></div>
          <div v-if="sub.trial"><dt class="text-caption text-muted">{{ t('billing.trialEnds') }}</dt><dd>{{ day(sub.trial.ends_at) }} <span class="text-muted">· {{ t('billing.daysLeft', { n: n(sub.trial.days_left) }) }}</span></dd></div>
          <div v-else><dt class="text-caption text-muted">{{ t('billing.termEnds') }}</dt><dd>{{ day(sub.term_ends_at) }}<span v-if="sub.cancel_at_period_end" class="text-warning"> · {{ t('billing.cancelAtEnd') }}</span></dd></div>
          <div v-if="sub.access.state === 'limited' || sub.access.grace_ends_at"><dt class="text-caption text-muted">{{ t('billing.access') }}</dt><dd>{{ sub.access.reason ? label('reason', sub.access.reason) : t('billing.full') }}<span v-if="sub.access.grace_ends_at" class="text-muted"> · {{ t('billing.graceEnds', { date: day(sub.access.grace_ends_at) }) }}</span></dd></div>
          <div v-if="sub.pending_change"><dt class="text-caption text-muted">{{ t('billing.pendingChange') }}</dt><dd><bdi>{{ sub.pending_change.plan }}</bdi> · {{ label('interval', sub.pending_change.interval) }} · {{ day(sub.pending_change.at) }}</dd></div>
          <div v-if="sub.coupon"><dt class="text-caption text-muted">{{ t('billing.coupon') }}</dt><dd><bdi class="font-mono" dir="ltr">{{ sub.coupon.code }}</bdi> · <bdi>{{ couponValue(sub.coupon, locale) }}</bdi><span class="text-muted"> · {{ sub.coupon.invoices_left === null ? t('billing.everyInvoice') : t('billing.invoicesLeft', { n: n(sub.coupon.invoices_left) }) }}</span></dd></div>
          <div v-if="sub.open_invoice"><dt class="text-caption text-muted">{{ t('billing.openInvoice') }}</dt><dd><bdi dir="ltr">{{ sub.open_invoice.number }}</bdi> · <bdi>{{ egp(sub.open_invoice.amount_due) }}</bdi> <span class="text-muted">· {{ t('billing.dueOn', { date: day(sub.open_invoice.due_at) }) }}</span></dd></div>
          <div><dt class="text-caption text-muted">{{ t('billing.methods') }}</dt><dd class="tabular-nums">{{ n(data.payment_methods) }}</dd></div>
        </dl>
        <template #footer>
          <div v-if="mayManage" class="flex flex-wrap gap-2">
            <UiButton size="sm" variant="secondary" :disabled="!canExtendTrial(sub)" @click="extendTrial">{{ t('billing.actions.extendTrial') }}</UiButton>
            <UiButton size="sm" variant="secondary" data-billing-action="credit" @click="grantCredit">{{ t('billing.actions.grantCredit') }}</UiButton>
            <UiButton size="sm" variant="secondary" :disabled="!sub" @click="applyCoupon">{{ t('billing.actions.applyCoupon') }}</UiButton>
          </div>
          <p v-else class="text-caption text-muted">{{ t('billing.noManage') }}</p>
        </template>
      </UiCard>

      <div class="flex flex-col gap-4">
        <UiCard :title="t('billing.usage')">
          <template v-if="data.usage">
            <p class="font-display text-h2 font-bold tabular-nums"><bdi>{{ n(data.usage.used) }} / {{ n(data.usage.included) }}</bdi></p>
            <p class="text-caption text-muted">{{ t('billing.usagePeriod', { from: day(data.usage.period.start), to: day(data.usage.period.end) }) }}</p>
          </template>
          <p v-else class="text-sm text-muted">{{ t('billing.noUsage') }}</p>
        </UiCard>
        <UiCard :title="t('billing.creditBalance')">
          <p class="font-display text-h2 font-bold tabular-nums"><bdi>{{ egp(data.credit.balance) }}</bdi></p>
          <p class="text-caption text-muted">{{ t('billing.creditHint') }}</p>
        </UiCard>
      </div>
    </div>

    <UiCard :title="t('billing.invoices')" flush>
      <UiEmptyState v-if="!data.invoices.length" compact icon="orders" :title="t('billing.noInvoices')" />
      <div v-else class="max-md:p-4">
        <UiTable :caption="t('billing.invoices')" :columns="invoiceColumns" :rows="data.invoices" stack class="md:rounded-none md:border-0">
          <template #cell-number="{ row }"><bdi dir="ltr">{{ row.number }}</bdi></template>
          <template #cell-status="{ row }"><UiBadge :tone="hqInvoiceTone(row.status)">{{ label('invoiceStatus', row.status) }}</UiBadge></template>
          <template #cell-kind="{ row }">{{ label('invoiceKind', row.kind) }}</template>
          <template #cell-issued_at="{ row }">{{ day(row.issued_at) }}</template>
          <template #cell-total="{ row }"><bdi>{{ egp(row.total, row.currency) }}</bdi><span v-if="row.credit_applied > 0" class="block text-caption text-muted">{{ t('billing.invoice.fromCredit', { amount: egp(row.credit_applied, row.currency) }) }}</span></template>
          <template #cell-amount_due="{ row }"><bdi>{{ egp(row.amount_due, row.currency) }}</bdi></template>
        </UiTable>
      </div>
    </UiCard>

    <div class="grid gap-4 lg:grid-cols-2">
      <UiCard :title="t('billing.payments')" flush>
        <UiEmptyState v-if="!data.payments.length" compact icon="info" :title="t('billing.noPayments')" />
        <div v-else class="max-md:p-4">
          <UiTable :caption="t('billing.payments')" :columns="paymentColumns" :rows="data.payments" stack class="md:rounded-none md:border-0">
            <template #cell-created_at="{ row }">{{ when(row.created_at) }}</template>
            <template #cell-status="{ row }"><UiBadge :tone="paymentTone(row.status)">{{ label('paymentStatus', row.status) }}</UiBadge><bdi v-if="row.failure_code" class="ms-1 font-mono text-xs text-muted" dir="ltr">{{ row.failure_code }}</bdi></template>
            <template #cell-method="{ row }">{{ label('paymentMethod', row.method) }} <bdi class="text-caption text-muted" dir="ltr">{{ row.gateway }}</bdi></template>
            <template #cell-amount="{ row }"><bdi>{{ egp(row.amount, row.currency) }}</bdi></template>
          </UiTable>
        </div>
      </UiCard>
      <UiCard :title="t('billing.creditHistory')" flush>
        <UiEmptyState v-if="!data.credit.entries.length" compact icon="info" :title="t('billing.noCredit')" />
        <div v-else class="max-md:p-4">
          <UiTable :caption="t('billing.creditHistory')" :columns="creditColumns" :rows="data.credit.entries" stack class="md:rounded-none md:border-0">
            <template #cell-created_at="{ row }">{{ when(row.created_at) }}</template>
            <template #cell-amount="{ row }"><bdi class="whitespace-nowrap" :class="row.amount < 0 ? 'text-muted' : 'font-semibold'">{{ egp(row.amount) }}</bdi></template>
            <template #cell-reason="{ row }"><span class="break-words">{{ row.reason }}</span></template>
            <template #cell-created_by="{ row }"><bdi class="break-all" dir="ltr">{{ row.created_by ?? '–' }}</bdi></template>
          </UiTable>
        </div>
      </UiCard>
    </div>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
