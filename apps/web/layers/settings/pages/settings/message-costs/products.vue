<script setup lang="ts">
import type { SettingsColumn } from '../../../utils/phoneTable'
import type { components } from '~/types/api'
import { costsBody, costsForm, costsProblems, inEffect, rateOk, shortRate } from '../../../utils/profitCosts'

/**
 * S22, what products and deliveries cost (#220 to #222), so every order shows its real profit: a cost per SKU from a
 * day on, the costs Trik assumes, exchange rates and ad spend. A new cost never changes older orders.
 */
type ProductCost = components['schemas']['ProductCost']
type FxRate = components['schemas']['FxRate']
const { t, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const { can } = usePermissions()
useHead({ title: () => `${t('costsPage.tabs.products')} · ${t('brand.name')}` })
const { optIn } = useFeatures()
const canManage = computed(() => can('profit.costs.manage'))
const allowed = computed(() => can('profit.finance.read'))
const { timeZone } = useWorkspaceSettings()
const today = computed(() => todayIn(timeZone.value))

// ---- the costs Trik assumes
const { data: settings, error, status, refresh } = useAsyncData(() => `profit-settings:${session.workspaceId}`, async () => (await call(useApi().GET('/profit/settings', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const loadError = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
const form = useSettingsDraft(() => (settings.value ? { ...costsForm(settings.value) } : null))
const f = form.draft
const currency = computed(() => settings.value?.currency ?? 'EGP')
const tried = ref(false)
const problems = computed(() => (tried.value && f.value ? costsProblems(f.value, currency.value) : {}))
const errorOf = (k: keyof ReturnType<typeof costsProblems>) => (problems.value[k] ? t(`profitCosts.errors.${problems.value[k]}`) : undefined)
const { busy, run, message } = useSettingsAction()
async function save() {
  tried.value = true
  if (!f.value || Object.keys(costsProblems(f.value, currency.value)).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => { settings.value = (await call(useApi().PUT('/profit/settings', { params: inWorkspace(), body: costsBody(f.value!, currency.value) }))).data; form.commit({ ...costsForm(settings.value) }); tried.value = false }, t('profitCosts.saved'))
}

// ---- costs per SKU
const costs = ref<ProductCost[]>([])
const next = ref<string | null>(null)
const list = reactive({ loading: true, failed: false })
const sku = ref('')
async function load(more = false) {
  if (!allowed.value) return
  const [ws, q] = [session.workspaceId, sku.value.trim()]
  list.loading = true
  list.failed = false
  try {
    const res = await call(useApi().GET('/profit/product-costs', { params: { ...inWorkspace(), query: { per_page: 20, ...(q ? { sku: q } : {}), ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (ws !== session.workspaceId || q !== sku.value.trim()) return
    costs.value = more ? [...costs.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    list.failed = !more
  } finally {
    list.loading = false
  }
}
watch([() => session.workspaceId, allowed], () => void load(), { immediate: true })
useLive('profit', async () => {
  const [ws, q] = [session.workspaceId, sku.value.trim()]
  const res = await call(useApi().GET('/profit/product-costs', { params: { ...inWorkspace(), query: { per_page: 20, ...(q ? { sku: q } : {}) } } }))
  if (ws !== session.workspaceId || q !== sku.value.trim()) return
  if (costs.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  costs.value = firstPageOver(costs.value, res.data, !!res.meta?.next_cursor)
}, { gap: 5_000, when: () => allowed.value && !list.loading })
const now = computed(() => inEffect(costs.value, (c) => c.sku, today.value))
const money = (amount: number, unit: string) => formatMoney({ amount, currency: unit }, locale.value)
const columns = computed<SettingsColumn[]>(() => [
  { id: 'sku', label: 'SKU', primary: true }, { id: 'cost', phone: 'end', label: t('profitCosts.cost'), numeric: true }, { id: 'from', phoneLabel: true, label: t('profitCosts.from') }, { id: 'note', label: t('profitCosts.note'), phoneEmpty: (c) => !(c as ProductCost).note }, { id: 'added', label: t('profitCosts.added') },
  ...(canManage.value ? [{ id: 'actions', label: t('rates.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
const adding = ref(false)
const cost = reactive({ sku: '', amount: '', currency: '', from: today.value, note: '' })
const costProblem = ref('')
let once = inWorkspaceOnce()
function start(c: ProductCost | null) {
  Object.assign(cost, { sku: c?.sku ?? '', amount: c ? minorUnitsToInput(c.cost, c.currency) : '', currency: c?.currency ?? settings.value?.currency ?? '', from: today.value, note: '' })
  costProblem.value = ''
  once = inWorkspaceOnce()
  adding.value = true
}
async function addCost() {
  const amount = parseMinorUnits(cost.amount, undefined, cost.currency.toUpperCase())
  costProblem.value = !cost.sku.trim() || !cost.from ? t('profitCosts.errors.fill') : amount === null ? t('profitCosts.errors.money') : !/^[A-Za-z]{3}$/.test(cost.currency) ? t('profitCosts.errors.currency') : ''
  if (costProblem.value) return
  await run('cost', async () => {
    await call(useApi().POST('/profit/product-costs', { params: once, body: { sku: cost.sku.trim(), cost: amount!, currency: cost.currency.toUpperCase(), effective_from: cost.from, note: cost.note.trim() || null } }))
    adding.value = false
    await load()
  }, t('profitCosts.costSaved'), (e) => { costProblem.value = message(e); once = inWorkspaceOnce(); return true })
}
async function removeCost(c: ProductCost) {
  if (!(await confirm({ title: t('profitCosts.removeTitle', { sku: c.sku }), body: t('profitCosts.removeBody'), confirmLabel: t('settingsUi.delete'), tone: 'danger' }))) return
  await run(`cost:${c.id}`, async () => {
    await call(useApi().DELETE('/profit/product-costs/{cost}', { params: { ...inWorkspace(), path: { cost: c.id } } }))
    costs.value = costs.value.filter((x) => x.id !== c.id)
  }, t('profitCosts.removed'))
}
const importing = ref(false)
async function send(file: File, key: string) {
  return (await call(useApi().POST('/profit/product-costs/import', {
    params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: { file: file as unknown as string },
    bodySerializer: () => { const d = new FormData(); d.append('file', file, file.name); return d },
  }))).data
}

// ---- exchange rates
const fx = useAsyncData(() => `fx-rates:${session.workspaceId}`, async () => (await call(useApi().GET('/profit/fx-rates', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const rates = computed(() => (fx.data.value ?? []).map((r) => ({ ...r, id: `${r.currency}:${r.effective_from}` })))
const fxNow = computed(() => new Set([...inEffect(rates.value, (r) => r.currency, today.value)].map((r) => r.id)))
const fxColumns = computed<SettingsColumn[]>(() => [
  { id: 'currency', label: t('profitCosts.currency'), primary: true }, { id: 'from', phoneLabel: true, label: t('profitCosts.from') }, { id: 'rate', phone: 'end', label: t('profitCosts.oneUnit', { currency: currency.value }), numeric: true }, { id: 'state', phone: 'chip', label: t('settingsUi.status') },
  ...(canManage.value ? [{ id: 'actions', label: t('rates.actions'), hideLabel: true, align: 'end' as const, class: 'w-px' }] : []),
])
const names = computed(() => new Intl.DisplayNames([intlLocale(locale.value)], { type: 'currency' }))
const nameOf = (code: string) => { try { return names.value.of(code) ?? code } catch { return code } }
const rating = ref(false)
const rate = reactive({ currency: 'USD', from: today.value, rate: '' })
const rateProblem = ref('')
function startRate() { Object.assign(rate, { currency: 'USD', from: today.value, rate: '' }); rateProblem.value = ''; rating.value = true }
async function addRate() {
  rateProblem.value = !/^[A-Za-z]{3}$/.test(rate.currency) || rate.currency.toUpperCase() === currency.value ? t('profitCosts.errors.currency') : !rateOk(rate.rate) ? t('profitCosts.errors.rate') : !rate.from ? t('profitCosts.errors.fill') : ''
  if (rateProblem.value) return
  await run('rate', async () => {
    await call(useApi().PUT('/profit/fx-rates', { params: inWorkspace(), body: { currency: rate.currency.toUpperCase(), effective_from: rate.from, rate: rate.rate.trim() } }))
    rating.value = false
    await fx.refresh()
  }, t('profitCosts.rateSaved'), (e) => { rateProblem.value = message(e); return true })
}
const removeRate = (r: FxRate) => run(`rate:${r.currency}:${r.effective_from}`, async () => {
  await call(useApi().DELETE('/profit/fx-rates/{currency}/{day}', { params: { ...inWorkspace(), path: { currency: r.currency, day: r.effective_from } } }))
  await fx.refresh()
}, t('profitCosts.rateRemoved'))

// ---- beside the page: this month's estimates, and a delivered order taken apart
const { data: report } = useAsyncData(() => `profit-month:${session.workspaceId}`, async () => {
  try { return (await call(useApi().GET('/analytics/profit', { params: { ...inWorkspace(), query: { from: `${today.value.slice(0, 8)}01`, to: today.value, by: 'day' } } }))).data.totals } catch { return null }
}, { watch: [() => session.workspaceId] })
const { data: example } = useAsyncData(() => `profit-example:${session.workspaceId}`, async () => {
  if (!can('orders.orders.view')) return null
  try {
    const order = (await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { status: 'delivered', per_page: 1 } } }))).data?.[0]
    return order?.id ? { number: order.number, profit: (await call(useApi().GET('/profit/orders/{order}', { params: { ...inWorkspace(), path: { order: order.id } } }))).data } : null
  } catch { return null }
}, { watch: [() => session.workspaceId, () => can('orders.orders.view')] })
const parts = computed(() => {
  const p = example.value?.profit
  if (!p) return []
  return [{ label: t('profitCosts.parts.revenue'), value: money(p.revenue, p.currency) }, ...(['product_cost', 'shipping_cost', 'return_cost', 'cod_fee', 'payment_fee', 'ad_cost', 'message_cost'] as const).filter((k) => p[k]).map((k) => ({ label: t(`profitCosts.parts.${k}`), value: `−${money(p[k], p.currency)}` }))]
})
</script>

<template>
  <SettingsFrame :title="t('costsPage.title')" :subtitle="t('profitCosts.sub')" feature="profit" permission="profit.finance.read" :dirty="f && canManage ? form.changes.value : undefined" :saving="busy === 'save'" @save="save" @discard="form.reset(); tried = false">
    <template #tabs><CostTabs /></template>
    <UiErrorState v-if="error" :message="t(loadError ? problemMessageKey(loadError.problem) : 'errors.generic')" :request-id="loadError?.problem.requestId" :retrying="status === 'pending'" @retry="refresh()" />
    <template v-else>
      <UiAlert v-if="!canManage" tone="info">{{ t('settingsUi.readOnly') }}</UiAlert>
      <UiAlert v-if="report?.estimated_orders" tone="warning">{{ t('profitCosts.estimated', { n: formatNumber(report.estimated_orders, locale), all: formatNumber(report.orders, locale) }, report.orders) }}</UiAlert>
      <SettingsCard :title="t('profitCosts.title')" :description="t('profitCosts.titleSub')">
        <template v-if="canManage" #actions>
          <UiButton size="sm" variant="secondary" @click="importing = true"><UiIcon name="upload" :size="14" />{{ t('shippingPage.paid.csv') }}</UiButton>
          <UiButton size="sm" variant="secondary" data-new-cost @click="start(null)"><UiIcon name="plus" :size="14" />{{ t('profitCosts.add') }}</UiButton>
        </template>
        <div class="px-4 py-2.5"><UiSearchField v-model="sku" class="w-full md:w-72" :label="t('profitCosts.search')" :placeholder="t('profitCosts.search')" :debounce="300" @search="load()" /></div>
        <SettingsTable :caption="t('profitCosts.title')" :columns="columns" :rows="costs" :stack-below="600" :loading="list.loading && !costs.length" :error="list.failed" :skeleton-rows="4" :loaded="costs.length" :has-more="!!next" :loading-more="list.loading" @load-more="load(true)">
          <template #cell-sku="{ row }"><span class="font-medium" dir="ltr">{{ row.sku }}</span></template>
          <template #cell-cost="{ row }"><bdi :class="now.has(row) ? 'font-semibold' : 'text-muted'">{{ money(row.cost, row.currency) }}</bdi></template>
          <template #cell-from="{ row }">{{ formatDate(row.effective_from, locale) }}<span v-if="row.effective_from > today" class="block text-caption text-muted">{{ t('profitCosts.later') }}</span></template>
          <template #cell-note="{ row }"><bdi>{{ row.note || '—' }}</bdi></template>
          <template #cell-added="{ row }">{{ row.source === 'csv' ? 'CSV' : t('profitCosts.byHand') }}</template>
          <template #phone-actions="{ row }">
            <RowMenu v-slot="{ close }" :label="t('settingsUi.team.actionsFor', { name: row.sku })">
              <UiMenuItem icon="plus" @click="close(false); start(row)">{{ t('profitCosts.newCost') }}</UiMenuItem>
              <UiMenuDivider />
              <UiMenuItem icon="trash" tone="danger" @click="close(false); removeCost(row)">{{ t('settingsUi.delete') }}</UiMenuItem>
            </RowMenu>
          </template>
          <template #cell-actions="{ row }"><UiButton size="sm" variant="ghost" @click="start(row)">{{ t('profitCosts.newCost') }}</UiButton><UiButton icon="trash" size="sm" variant="ghost" :label="t('profitCosts.removeOne', { sku: row.sku })" :loading="busy === `cost:${row.id}`" @click="removeCost(row)" /></template>
          <template #empty><UiEmptyState v-if="sku" variant="filtered" compact :title="t('profitCosts.noMatch')" /><UiEmptyState v-else compact icon="coin" :title="t('profitCosts.empty')" :body="t('profitCosts.emptyBody')" /></template>
          <template #error><UiErrorState compact :message="t('errors.generic')" @retry="load()" /></template>
        </SettingsTable>
      </SettingsCard>

      <UiSkeleton v-if="!f" class="h-64" />
      <SettingsCard v-else :title="t('profitCosts.assumed')" :description="t('profitCosts.assumedSub')">
        <SettingsRow :label="t('profitCosts.shipping')" :hint="t('profitCosts.shippingHint')" auto><UiInput v-model="f.shipping" class="w-full md:w-32" :label="t('profitCosts.shipping')" hide-label :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="errorOf('shipping')" :disabled="!canManage" /></SettingsRow>
        <SettingsRow :label="t('profitCosts.returns')" :hint="t('profitCosts.returnsHint')" auto><UiInput v-model="f.returns" class="w-full md:w-32" :label="t('profitCosts.returns')" hide-label :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="errorOf('returns')" :disabled="!canManage" /></SettingsRow>
        <SettingsRow :label="t('profitCosts.cod')" :hint="t('profitCosts.codHint')" auto>
          <div class="flex w-full items-start gap-2 md:w-auto"><UiInput v-model="f.codPercent" class="min-w-0 flex-1 md:w-24" :label="t('profitCosts.codPercent')" hide-label suffix="%" inputmode="decimal" dir="ltr" :error="errorOf('codPercent')" :disabled="!canManage" /><span class="mt-2 text-caption text-muted">{{ t('profitCosts.plus') }}</span><UiInput v-model="f.codFixed" class="min-w-0 flex-1 md:w-28" :label="t('profitCosts.codFixed')" hide-label :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="errorOf('codFixed')" :disabled="!canManage" /></div>
        </SettingsRow>
        <SettingsRow :label="t('profitCosts.payment')" :hint="t('profitCosts.paymentHint')" auto><UiInput v-model="f.payment" class="w-full md:w-32" :label="t('profitCosts.payment')" hide-label suffix="%" inputmode="decimal" dir="ltr" :error="errorOf('payment')" :disabled="!canManage" /></SettingsRow>
        <SettingsRow :label="t('profitCosts.messages')" :hint="t('profitCosts.messagesHint')" inline><UiSwitch v-model="f.messages" :label="t('profitCosts.messages')" hide-label :disabled="!canManage" /></SettingsRow>
      </SettingsCard>

      <SettingsCard :title="t('profitCosts.fx')" :description="t('profitCosts.fxSub')">
        <template v-if="canManage" #actions><UiButton size="sm" variant="secondary" @click="startRate"><UiIcon name="plus" :size="14" />{{ t('profitCosts.addRate') }}</UiButton></template>
        <SettingsTable :caption="t('profitCosts.fx')" :columns="fxColumns" :rows="rates" :stack-below="520" :loading="fx.status.value === 'pending' && !fx.data.value" :error="!!fx.error.value" :skeleton-rows="2">
          <template #cell-currency="{ row }"><span class="font-medium">{{ nameOf(row.currency) }}</span> <span class="text-muted" dir="ltr">({{ row.currency }})</span></template>
          <template #cell-from="{ row }">{{ formatDate(row.effective_from, locale) }}</template>
          <template #cell-rate="{ row }"><bdi>{{ shortRate(row.rate) }}</bdi></template>
          <template #cell-state="{ row }"><UiChip :tone="fxNow.has(row.id) ? 'ok' : row.effective_from > today ? 'info' : 'mute'">{{ t(fxNow.has(row.id) ? 'profitCosts.inUse' : row.effective_from > today ? 'discounts.state.scheduled' : 'profitCosts.older') }}</UiChip></template>
          <template #cell-actions="{ row }"><UiButton icon="trash" size="sm" variant="ghost" :label="t('profitCosts.removeRate', { currency: row.currency })" :loading="busy === `rate:${row.id}`" @click="removeRate(row)" /></template>
          <template #empty><UiEmptyState compact :title="t('profitCosts.noRates')" /></template>
          <template #error><UiErrorState compact :message="t('errors.generic')" @retry="fx.refresh()" /></template>
        </SettingsTable>
        <template #footer>{{ t('profitCosts.fxNote') }}</template>
      </SettingsCard>
      <AdAccounts v-if="allowed && optIn('ad_spend')" />
    </template>

    <UiModal v-model="adding" :title="t('profitCosts.add')">
      <form id="cost-form" class="flex flex-col gap-3" novalidate @submit.prevent="addCost">
        <UiAlert v-if="costProblem" tone="danger" live="assertive">{{ costProblem }}</UiAlert>
        <UiInput v-model="cost.sku" label="SKU" maxlength="100" dir="ltr" required />
        <div class="grid grid-cols-2 gap-3"><UiInput v-model="cost.amount" :label="t('profitCosts.cost')" inputmode="decimal" dir="ltr" required /><UiInput v-model="cost.currency" :label="t('profitCosts.currency')" maxlength="3" dir="ltr" required /></div>
        <UiDateField v-model="cost.from" :label="t('profitCosts.fromDay')" :hint="t('profitCosts.fromHint')" required />
        <UiInput v-model="cost.note" :label="t('profitCosts.note')" maxlength="200" dir="auto" />
      </form>
      <template #footer><UiButton variant="secondary" @click="adding = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="cost-form" :loading="busy === 'cost'">{{ t('profitCosts.saveCost') }}</UiButton></template>
    </UiModal>
    <UiModal v-model="rating" :title="t('profitCosts.addRate')" size="sm">
      <form id="rate-fx" class="flex flex-col gap-3" novalidate @submit.prevent="addRate">
        <UiAlert v-if="rateProblem" tone="danger" live="assertive">{{ rateProblem }}</UiAlert>
        <div class="grid grid-cols-2 gap-3"><UiInput v-model="rate.currency" :label="t('profitCosts.currency')" maxlength="3" dir="ltr" required /><UiInput v-model="rate.rate" :label="t('profitCosts.oneUnit', { currency })" inputmode="decimal" dir="ltr" required /></div>
        <UiDateField v-model="rate.from" :label="t('profitCosts.fromDay')" required />
      </form>
      <template #footer><UiButton variant="secondary" @click="rating = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="rate-fx" :loading="busy === 'rate'">{{ t('profitCosts.saveRate') }}</UiButton></template>
    </UiModal>
    <CsvImportModal v-model="importing" :title="t('profitCosts.importTitle')" :hint="t('profitCosts.importHint')" :send="send" @done="load()" />

    <template #aside>
      <SettingsCard v-if="example" :title="t('profitCosts.exampleTitle')" :description="t('profitCosts.example', { number: String(example.number).replace(/^#/, '') })" padded>
        <SettingsFacts :facts="parts" />
        <p class="mt-2 flex justify-between gap-3 border-t border-line pt-2 text-caption font-semibold"><span>{{ t('profitCosts.net') }}</span><NetProfit :profit="{ amount: example.profit.profit, currency: example.profit.currency, estimated: example.profit.estimated, costed: example.profit.costed }" /></p>
        <p v-if="example.profit.missing.length" class="mt-2 text-caption text-warning">{{ t('profitCosts.missing') }}</p>
      </SettingsCard>
      <SettingsNotes :title="t('riskPage.how')" :items="[t('profitCosts.how1'), t('profitCosts.how2'), t('profitCosts.how3')]" />
    </template>
  </SettingsFrame>
</template>
