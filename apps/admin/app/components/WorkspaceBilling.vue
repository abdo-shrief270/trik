<script setup lang="ts">
import type { ActionField, ActionInput } from './ActionDialog.vue'

/**
 * A workspace's billing (#149–#152, #292, #371): the subscription, this period's usage, invoices, payments and the
 * credit ledger, for anyone with `platform.workspaces.view`. The three money actions (extend the trial, grant
 * credit, apply a code) need `platform.billing.manage`, a reason and a fresh code: ActionDialog and adminCall do
 * that part, as for every other HQ action.
 */
const props = defineProps<{ workspaceId: string; workspaceName: string }>()
const { t, te, locale } = useI18n()
const w = useFeatureWords()
onMounted(w.loadPlans)
const session = useAdminSession()
const toast = useToast()
const staff = useStaffNames()
const api = useAdminApi()

const data = ref<AdminBilling | null>(null)
const failed = ref(false)
const loading = ref(true)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  failed.value = false
  try {
    data.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/billing', { params: { path: { workspace: props.workspaceId } } }))).data
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
useLive('billing', () => load('quiet'), { gap: 5_000 })
onMounted(load)

const sub = computed(() => data.value?.subscription ?? null)
// the subscription's own currency, as the API says it: what a credit is granted in
const currency = computed(() => data.value?.credit.currency ?? sub.value?.plan.currency ?? data.value?.invoices[0]?.currency ?? 'EGP')
const egp = (v: number | null | undefined, c?: string) => hqMoney(v, locale.value, c ?? currency.value)
const n = (v: number | null | undefined) => formatNumber(v ?? 0, locale.value)
const day = (iso?: string | null) => (iso ? formatDate(iso, locale.value, 'medium', 'Africa/Cairo') : '–')
const when = (iso?: string | null) => (iso ? dateTime(iso, locale.value) : '–')
const mayManage = computed(() => session.can('platform.billing.manage'))
const explain = (p: ApiProblem) => { const key = hqBillingErrorKey(p); return key ? t(key) : null }

type Dialog = { title: string; target: string; description: string; fields: ActionField; resend?: boolean; run: (input: ActionInput) => Promise<void> }
const dialog = ref<Dialog | null>(null)

/** One key per dialog: the same request sent again (no answer came) extends or grants once. */
const once = () => ({ path: { workspace: props.workspaceId }, header: { 'Idempotency-Key': crypto.randomUUID() } })

function extendTrial() {
  const params = once()
  dialog.value = {
    title: t('billing.actions.extendTrial'),
    resend: true,
    target: props.workspaceName,
    description: t(sub.value?.status === 'expired' ? 'billing.actions.reopenTrialHint' : 'billing.actions.extendTrialHint'),
    fields: { value: { label: t('billing.actions.days'), hint: t('billing.actions.daysHint'), inputmode: 'numeric', valid: (v) => parseTrialDays(v) !== null, invalid: t('billing.actions.daysInvalid') } },
    run: async ({ reason, value }) => {
      const days = parseTrialDays(value ?? '')
      if (days === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/trial', { params, body: { days, reason } }))).data
      toast.success(t('billing.actions.done.trial', { n: n(days) }, days))
    },
  }
}
function grantCredit() {
  const params = once()
  const c = currency.value as 'EGP' // the one on screen is the one sent
  dialog.value = {
    title: t('billing.actions.grantCredit'),
    resend: true,
    target: props.workspaceName,
    description: t('billing.actions.grantCreditHint'),
    fields: { value: { label: t('billing.actions.amount'), hint: t('billing.actions.amountHint'), suffix: currencyLabel(c, locale.value), inputmode: 'decimal', valid: (v) => parseCredit(v) !== null, invalid: t('billing.actions.amountInvalid') } },
    run: async ({ reason, value }) => {
      // whole piastres, parsed from the text: never a float
      const amount = parseCredit(value ?? '')
      if (amount === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/credits', { params, body: { amount, currency: c, reason } }))).data
      toast.success(t('billing.actions.done.credit', { amount: egp(amount, c) }))
    },
  }
}
function applyCoupon() {
  const params = { path: { workspace: props.workspaceId } }
  dialog.value = {
    title: t('billing.actions.applyCoupon'),
    target: props.workspaceName,
    description: t('billing.actions.applyCouponHint'),
    fields: { value: { label: t('billing.actions.code'), hint: t('billing.actions.codeHint'), inputmode: 'text', valid: (v) => parseCode(v) !== null, invalid: t('billing.actions.codeInvalid') } },
    run: async ({ reason, value }) => {
      const code = parseCode(value ?? '')
      if (code === null) return
      data.value = (await adminCall(() => api.POST('/admin/workspaces/{workspace}/billing/coupon', { params, body: { code, reason } }))).data
      toast.success(t('billing.actions.done.coupon', { code }))
    },
  }
}

// the billing currency (#147, owner staff): the country decides, an override wins, from the next term
const CURRENCIES = ['EGP', 'SAR', 'AED', 'USD'] as const
const mayCurrency = computed(() => session.can('platform.billing.currency'))
const money = computed(() => data.value?.billing_currency ?? null)
const check = computed(() => data.value?.country_check ?? null)
const country = (code?: string | null) => { if (!code) return t('billing.unknownCountry'); try { return new Intl.DisplayNames([intlLocale(locale.value)], { type: 'region' }).of(code) ?? code } catch { return code } }
/** what is due, a sum per currency: a workspace whose currency changed can owe in two */
const dueText = computed(() => Object.entries(openInvoices.value.reduce<Record<string, number>>((all, x) => ({ ...all, [x.currency]: (all[x.currency] ?? 0) + x.amount_due }), {})).map(([c, v]) => egp(v, c)).join(' + '))
const coin = (c?: string | null) => (c ? currencyLabel(c, locale.value) : '')
const currencyOptions = computed(() => [{ value: '', label: t('billing.byCountry', { currency: coin(money.value?.country_currency) }) }, ...CURRENCIES.map((c) => ({ value: c, label: coin(c) }))])
// the select shows the currency being asked for only while its dialog is open: cancelled, it is back to what is saved
const billIn = ref('')
watch([() => money.value?.override, dialog], () => { if (!dialog.value) billIn.value = money.value?.override ?? '' }, { immediate: true })
function setCurrency(to: string) {
  if (to === (money.value?.override ?? '')) return
  const params = { path: { workspace: props.workspaceId } }
  dialog.value = {
    title: to ? t('billing.currencyTitle', { currency: coin(to) }) : t('billing.currencyClear'),
    target: props.workspaceName,
    description: t('billing.currencyRule'),
    fields: {},
    run: async ({ reason }) => {
      data.value = (await adminCall(() => api.PUT('/admin/workspaces/{workspace}/billing/currency', { params, body: { currency: (to || null) as 'EGP' | null, reason } }))).data
      toast.success(t('billing.currencyDone'))
    },
  }
}
/** credit left, per currency: credit pays only invoices in its own */
const balances = computed(() => { const c = data.value?.credit; const all = { ...(c?.balances ?? {}), [currency.value]: c?.balance ?? 0 }; return Object.entries(all).filter(([k, v]) => v || k === currency.value).map(([k, v]) => egp(v, k)).join(' + ') })
const openInvoices = computed(() => (data.value?.invoices ?? []).filter((x) => x.status === 'open'))
const used = computed(() => { const u = data.value?.usage; return u ? { ...u, over: Math.max(0, u.used - u.included) } : null })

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
  <WsTab>
    <template #bar>
      <HqStrip v-if="check?.mismatch" tone="warning">
        <strong class="font-semibold">{{ t('billing.mismatch') }}</strong> · {{ t('billing.mismatchBody', { country: country(check.declared), currency: coin(money?.currency ?? currency), numbers: [...new Set(check.numbers.map((x) => country(x.country)))].join(t('states.listSep')) }) }}
      </HqStrip>
    </template>
    <UiErrorState v-if="failed && !data" compact :message="t('billing.failed')" :retrying="loading" @retry="load" />
    <div v-else-if="!data" class="flex flex-col gap-4" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeleton class="h-48 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
    <template v-else>
      <HqCard :title="t('billing.subscription')">
        <template v-if="sub" #chips><UiChip :tone="chipOf(subscriptionTone(sub.status))">{{ label('status', sub.status) }}</UiChip><UiChip :tone="sub.access.state === 'limited' ? 'warn' : 'mute'">{{ sub.access.state === 'limited' ? t('billing.limited') : t('billing.full') }}</UiChip></template>
        <template v-if="mayManage" #end><UiButton size="sm" variant="secondary" :disabled="!canExtendTrial(sub)" @click="extendTrial">{{ t('billing.actions.extendTrial') }}</UiButton></template>
        <UiEmptyState v-if="!sub" compact icon="info" :title="t('billing.none')" :body="t('billing.noneBody')" />
        <template v-else>
          <dl class="grid grid-cols-2 gap-x-6 gap-y-4 md:grid-cols-4">
            <div><dt class="text-caption text-muted">{{ t('billing.plan') }}</dt><dd><span class="font-semibold"><bdi>{{ w.plan(sub.plan.key) }}</bdi> · {{ label('interval', sub.interval) }}</span><span class="block text-caption text-muted"><bdi>{{ egp(sub.interval === 'year' ? sub.plan.annual_price : sub.plan.monthly_price, sub.plan.currency) }}</bdi><template v-if="sub.status === 'trialing' && !sub.plan_chosen"> · {{ t('billing.notChosen') }}</template></span></dd></div>
            <div><dt class="text-caption text-muted">{{ t(sub.trial ? 'billing.trialEnds' : 'billing.termEnds') }}</dt><dd><span class="font-semibold">{{ day(sub.trial?.ends_at ?? sub.term_ends_at) }}</span><span class="block text-caption" :class="sub.cancel_at_period_end ? 'text-warning' : 'text-muted'">{{ sub.trial ? t('billing.daysLeft', { n: n(sub.trial.days_left) }) : sub.cancel_at_period_end ? t('billing.cancelAtEnd') : '' }}</span></dd></div>
            <div><dt class="text-caption text-muted">{{ t('billing.coupon') }}</dt><dd><template v-if="sub.coupon"><span class="font-semibold"><bdi dir="ltr">{{ sub.coupon.code }}</bdi> · <bdi>{{ couponValue(sub.coupon, locale) }}</bdi></span><span class="block text-caption text-muted">{{ sub.coupon.invoices_left === null ? t('billing.everyInvoice') : t('billing.invoicesLeft', { n: n(sub.coupon.invoices_left) }) }}</span></template><span v-else class="font-semibold">–</span></dd></div>
            <div><dt class="text-caption text-muted">{{ t('billing.pendingChange') }}</dt><dd><template v-if="sub.pending_change"><span class="font-semibold"><bdi>{{ w.plan(sub.pending_change.plan) }}</bdi> · {{ label('interval', sub.pending_change.interval) }}</span><span class="block text-caption text-muted">{{ day(sub.pending_change.at) }}</span></template><span v-else class="font-semibold">–</span></dd></div>
          </dl>
          <p v-if="sub.access.state === 'limited' || sub.access.grace_ends_at" class="mt-3 text-warning">{{ sub.access.reason ? label('reason', sub.access.reason) : t('billing.access') }}<template v-if="sub.access.grace_ends_at"> · {{ t('billing.graceEnds', { date: day(sub.access.grace_ends_at) }) }}</template></p>
          <p v-if="sub.open_invoice" class="mt-2 text-warning">{{ t('billing.openInvoice') }}: <bdi dir="ltr">{{ sub.open_invoice.number }}</bdi> · <bdi>{{ egp(sub.open_invoice.amount_due, sub.currency) }}</bdi> · {{ t('billing.dueOn', { date: day(sub.open_invoice.due_at) }) }}</p>
          <div class="mt-4 border-t border-line pt-3.5">
            <template v-if="used">
              <p class="flex flex-wrap items-baseline justify-between gap-2"><span>{{ t('billing.usage') }} <span class="text-caption text-muted">{{ t('billing.usagePeriod', { from: day(used.period.start), to: day(used.period.end) }) }}</span></span><bdi class="tabular-nums"><strong class="font-semibold">{{ n(used.used) }}</strong> <span class="text-muted">{{ t('billing.ofBundle', { n: n(used.included) }) }}</span></bdi></p>
              <UiProgress class="mt-2" :label="t('billing.usage')" :value="Math.min(used.used, used.included)" :max="Math.max(used.included, 1)" :value-text="`${n(used.used)} / ${n(used.included)}`" :tone="used.over ? 'warning' : 'indigo'" />
              <p class="mt-2 text-caption text-muted">{{ t('billing.overagePrice', { price: egp(sub.plan.overage_price, sub.plan.currency) }) }}<template v-if="used.over"> · {{ t('billing.over', { n: n(used.over) }) }}</template></p>
            </template>
            <p v-else class="text-muted">{{ t('billing.noUsage') }}</p>
          </div>
        </template>
      </HqCard>

      <HqCard :title="t('billing.invoices')" :sub="openInvoices.length ? t('billing.openLine', { n: n(openInvoices.length), amount: dueText }) : undefined" flush>
        <UiEmptyState v-if="!data.invoices.length" compact icon="orders" :title="t('billing.noInvoices')" />
        <div v-else class="min-w-0">
          <HqTable :caption="t('billing.invoices')" :columns="invoiceColumns" :rows="data.invoices" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="row.number" :lines="[[label('invoiceKind', row.kind), day(row.issued_at)], row.credit_applied > 0 && t('billing.invoice.fromCredit', { amount: egp(row.credit_applied, row.currency) }), row.amount_due > 0 && `${t('billing.invoice.due')}: ${egp(row.amount_due, row.currency)}`]"><template #end><span class="block text-body font-semibold text-ink"><bdi>{{ egp(row.total, row.currency) }}</bdi></span><UiChip :tone="chipOf(hqInvoiceTone(row.status))">{{ label('invoiceStatus', row.status) }}</UiChip></template></HqRow></template>
            <template #cell-number="{ row }"><bdi class="font-semibold" dir="ltr">{{ row.number }}</bdi></template>
            <template #cell-status="{ row }"><UiChip :tone="chipOf(hqInvoiceTone(row.status))">{{ label('invoiceStatus', row.status) }}</UiChip></template>
            <template #cell-kind="{ row }">{{ label('invoiceKind', row.kind) }}</template>
            <template #cell-issued_at="{ row }">{{ day(row.issued_at) }}</template>
            <template #cell-total="{ row }"><bdi>{{ egp(row.total, row.currency) }}</bdi><span v-if="row.credit_applied > 0" class="block text-caption text-muted">{{ t('billing.invoice.fromCredit', { amount: egp(row.credit_applied, row.currency) }) }}</span></template>
            <template #cell-amount_due="{ row }"><bdi>{{ egp(row.amount_due, row.currency) }}</bdi></template>
          </HqTable>
        </div>
      </HqCard>

      <HqCard :title="t('billing.creditHistory')" :sub="t('billing.balance', { amount: balances })" flush>
        <template v-if="mayManage" #end><UiButton size="sm" variant="secondary" data-billing-action="credit" @click="grantCredit">{{ t('billing.actions.grantCredit') }}</UiButton></template>
        <UiEmptyState v-if="!data.credit.entries.length" compact icon="info" :title="t('billing.noCredit')" />
        <div v-else class="min-w-0">
          <HqTable :caption="t('billing.creditHistory')" :columns="creditColumns" :rows="data.credit.entries" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="row.reason" :lines="[[when(row.created_at), staff.name(row.created_by)]]"><template #end><bdi class="text-body font-semibold text-ink">{{ egp(row.amount, row.currency) }}</bdi></template></HqRow></template>
            <template #cell-created_at="{ row }"><span class="font-normal">{{ when(row.created_at) }}</span></template>
            <template #cell-amount="{ row }"><bdi class="whitespace-nowrap" :class="row.amount < 0 ? 'text-muted' : 'font-semibold'">{{ egp(row.amount, row.currency) }}</bdi></template>
            <template #cell-reason="{ row }"><span class="break-words"><bdi>{{ row.reason }}</bdi></span></template>
            <template #cell-created_by="{ row }"><HqPerson :name="row.created_by" /></template>
          </HqTable>
        </div>
        <template #footer>{{ t('billing.creditHint') }}</template>
      </HqCard>

      <HqCard :title="t('billing.payments')" flush>
        <UiEmptyState v-if="!data.payments.length" compact icon="info" :title="t('billing.noPayments')" />
        <div v-else class="min-w-0">
          <HqTable :caption="t('billing.payments')" :columns="paymentColumns" :rows="data.payments" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="when(row.created_at)" :lines="[[label('paymentMethod', row.method), row.gateway, row.failure_code]]"><template #end><span class="block text-body font-semibold text-ink"><bdi>{{ egp(row.amount, row.currency) }}</bdi></span><UiChip :tone="chipOf(paymentTone(row.status))">{{ label('paymentStatus', row.status) }}</UiChip></template></HqRow></template>
            <template #cell-created_at="{ row }"><span class="font-normal">{{ when(row.created_at) }}</span></template>
            <template #cell-status="{ row }"><UiChip :tone="chipOf(paymentTone(row.status))">{{ label('paymentStatus', row.status) }}</UiChip><HqCode v-if="row.failure_code" class="ms-1.5" :value="row.failure_code" /></template>
            <template #cell-method="{ row }">{{ label('paymentMethod', row.method) }} <bdi class="text-caption text-muted" dir="ltr">{{ row.gateway }}</bdi></template>
            <template #cell-amount="{ row }"><bdi>{{ egp(row.amount, row.currency) }}</bdi></template>
          </HqTable>
        </div>
      </HqCard>
    </template>

    <template v-if="data" #side>
      <HqCard v-if="money" :title="t('billing.currency')">
        <UiSelect v-if="mayCurrency" v-model="billIn" :label="t('billing.billIn')" :options="currencyOptions" @update:model-value="setCurrency" />
        <p class="mt-2 mb-1 text-caption text-muted">{{ t('billing.currencyRule') }}</p>
        <HqFacts>
          <HqFact :label="t('billing.billedIn')" :value="coin(money.currency)" />
          <HqFact :label="t('billing.why')" :value="t(`billing.currencySource.${money.source}`)" />
          <HqFact :label="t('billing.workspaceCountry')" :value="country(money.country)" />
          <HqFact v-for="(x, i) in check?.numbers ?? []" :key="i" :label="t('billing.numberCountry')"><UiChip v-if="x.country !== check!.declared" tone="warn">{{ country(x.country) }}</UiChip><template v-else>{{ country(x.country) }}</template></HqFact>
        </HqFacts>
      </HqCard>
      <HqCard :title="t('billing.coupon')">
        <p v-if="sub?.coupon"><HqCode :value="sub.coupon.code" /> <bdi class="text-caption text-muted">{{ couponValue(sub.coupon, locale) }}</bdi></p>
        <p v-else class="text-muted">{{ t('billing.noCoupon') }}</p>
        <UiButton v-if="mayManage" class="mt-2.5" size="sm" variant="secondary" :disabled="!sub" @click="applyCoupon">{{ t('billing.actions.applyCoupon') }}</UiButton>
      </HqCard>
      <HqCard :title="t('billing.methods')">
        <HqFacts v-if="sub?.payment_method">
          <HqFact :label="sub.payment_method.brand ?? sub.payment_method.gateway"><bdi dir="ltr">{{ sub.payment_method.last4 ? `•••• ${sub.payment_method.last4}` : '–' }}</bdi></HqFact>
          <HqFact v-if="sub.payment_method.expires" :label="t('billing.cardExpires')"><bdi dir="ltr">{{ sub.payment_method.expires }}</bdi></HqFact>
        </HqFacts>
        <p v-else class="text-muted">{{ t('billing.methodsN', { n: n(data.payment_methods) }) }}</p>
      </HqCard>
      <p v-if="!mayManage" class="text-caption text-muted">{{ t('billing.noManage') }}</p>
      <NotesPanel subject-type="workspace" :subject-id="workspaceId" />
    </template>
  </WsTab>
  <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
</template>
