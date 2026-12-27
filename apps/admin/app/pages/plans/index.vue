<script setup lang="ts">
import UiSheet from '../../../../web/layers/ui/components/UiSheet.vue'
import HqCard from '~/components/HqCard.vue'
import type { AdminPlan, OtherCurrency, PlanBody, PlanField, PlanForm, PriceBody, PriceForm } from '~/utils/plans'

/**
 * Plans and prices (owner staff, `platform.plans.manage`): the catalogue sellers choose from, and the editor: a card under the table on a
 * desktop, a sheet on a phone. A
 * change applies to new subscriptions and renewals, never to a running term (the API keeps each subscription's
 * terms). Saving shows what changes first (before → after), then needs a reason and a fresh code (adminCall asks).
 */
const { t, locale } = useI18n()
const api = useAdminApi()
const toast = useToast()
useHead({ title: () => `${t('nav.plans')} · Trik HQ` })

type Listed = AdminPlan & { subscriptions?: { trialing?: number; active?: number; past_due?: number }; monthly_revenue?: Record<string, number> }
const plans = ref<Listed[]>([])
const totals = ref<{ workspaces: number; monthly_revenue: Record<string, number> } | null>(null)
const loading = ref(true)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  try {
    const res = await adminCall(() => api.GET('/admin/billing/plans'))
    plans.value = res.data
    totals.value = res.meta ?? null
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
useLive(['plans', 'billing'], () => load('quiet'), { gap: 5_000 })
onMounted(load)

const n = (v: number) => formatNumber(v, locale.value)
const money = (v: number) => hqMoney(v, locale.value)
const name = (p: AdminPlan) => (locale.value === 'ar' ? p.names.ar : p.names.en)
const people = (p: Listed) => (p.subscriptions?.trialing ?? 0) + (p.subscriptions?.active ?? 0) + (p.subscriptions?.past_due ?? 0)
const revenue = (r?: Record<string, number> | null) => Object.entries(r ?? {}).filter(([, v]) => v > 0).map(([c, v]) => hqMoney(v, locale.value, c)).join(t('states.listSep'))
const priceIn = (p: Listed, c: OtherCurrency) => { const x = p.prices?.[c]; return x ? hqMoney(x.monthly_price, locale.value, c) : '–' }
const columns = computed<HqColumn[]>(() => [
  { id: 'plan', label: t('plans.columns.plan'), primary: true },
  { id: 'price', label: currencyLabel('EGP', locale.value) },
  ...OTHER_CURRENCIES.map((c) => ({ id: `price-${c}`, label: currencyLabel(c, locale.value) })),
  { id: 'bundle', label: t('plans.columns.bundle') },
  { id: 'people', label: t('plans.columns.people') },
  { id: 'broadcast', label: t('plans.columns.broadcast'), numeric: true },
  { id: 'workspaces', label: t('nav.workspaces'), numeric: true },
  { id: 'state', label: t('workspaces.state') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])

// the editor: the form, then the confirm step with the changes
const editing = ref<AdminPlan | null>(null)
const open = computed({ get: () => editing.value !== null, set: (v: boolean) => { if (!v) editing.value = null } })
const desk = useDesk()
const { count } = useWhen()
const shell = computed(() => (desk.value ? HqCard : UiSheet))
const shellProps = computed(() => {
  const p = editing.value
  const title = p ? t('plans.editTitle', { plan: name(p) }) : ''
  return desk.value ? { title, tone: 'current' as const, sub: p ? t('plans.nextVersion', { v: n(p.version), next: n(p.version + 1) }) : undefined } : { title, modelValue: open.value, 'onUpdate:modelValue': (v: boolean) => (open.value = v) }
})
const editor = ref<HTMLElement | null>(null)
const form = reactive<PlanForm>({} as PlanForm)
const invalid = ref<(PlanField | 'reason')[]>([])
const prices = ref<PriceForm>(priceForm(null))
const badPrices = ref<OtherCurrency[]>([])
const pending = ref<{ body: PlanBody & { prices?: PriceBody }; changed: PlanField[] } | null>(null)
const busy = ref(false)
const error = ref<string | null>(null)
const unchanged = ref(false)
const err = (f: PlanField | 'reason') => (invalid.value.includes(f) ? t(`plans.invalid.${f}`) : undefined)

function edit(p: AdminPlan) {
  Object.assign(form, planForm(p))
  prices.value = priceForm(p.prices)
  badPrices.value = []
  invalid.value = []
  pending.value = null
  error.value = null
  unchanged.value = false
  editing.value = p
  // the card opens under the table: bring it into view and put the keyboard in it (a sheet does that by itself)
  if (desk.value) nextTick(() => { editor.value?.scrollIntoView({ block: 'nearest' }); editor.value?.querySelector<HTMLElement>('input')?.focus({ preventScroll: true }) })
}
function review() {
  if (!editing.value) return
  const built = planChanges(editing.value, form)
  error.value = null
  const other = priceChanges(editing.value.prices, prices.value)
  badPrices.value = other.invalid
  invalid.value = built.ok ? [] : built.fields
  if (!built.ok || other.invalid.length) return
  const priced = Object.keys(other.body).length > 0
  unchanged.value = built.changed.length === 0 && !priced
  if (!unchanged.value) pending.value = { body: { ...built.body, ...(priced ? { prices: other.body } : {}) }, changed: built.changed }
}
const diff = computed(() => (editing.value && pending.value ? planDiff(editing.value, pending.value.body, pending.value.changed) : []))
const priceDiff = computed(() => Object.entries(pending.value?.body.prices ?? {}).map(([c, v]) => {
  const b = editing.value?.prices?.[c]
  const text = (x?: { monthly_price: number; overage_price: number } | null) => (x ? `${hqMoney(x.monthly_price, locale.value, c)} + ${hqMoney(x.overage_price, locale.value, c)}` : t('plans.notSold'))
  return { currency: c, before: text(b), after: text(v) }
}))
const fieldText = (f: PlanField, v: string | number | boolean) => planFieldText(f, v, locale.value, t('plans.onSale'), t('plans.hidden'))
// the yearly price after the change, when the price or the discount changes
const yearly = computed(() => {
  const p = editing.value
  const b = pending.value?.body
  if (!p || !b || (b.monthly_price === undefined && b.annual_discount_percent === undefined)) return null
  return { before: p.annual_price, after: annualPrice(b.monthly_price ?? p.monthly_price, b.annual_discount_percent ?? p.annual_discount_percent) }
})

async function save() {
  const p = editing.value
  if (!p || !pending.value || busy.value) return
  const body = pending.value.body // what the confirm step shows is what is sent, whatever is opened meanwhile
  busy.value = true
  error.value = null
  try {
    // "before → after" was read when the editor opened: someone else's change since then has to be seen first
    const rows = (await adminCall(() => api.GET('/admin/billing/plans'))).data
    const latest = rows.find((x) => x.key === p.key)
    if (latest && latest.version !== p.version && editing.value?.key === p.key) {
      plans.value = rows
      edit(latest)
      form.reason = body.reason
      error.value = t('plans.changedMeanwhile')
      return
    }
    const saved = (await adminCall(() => api.PATCH('/admin/billing/plans/{plan}', { params: { path: { plan: p.key } }, body }))).data
    plans.value = plans.value.map((x) => (x.key === saved.key ? { ...x, ...saved } : x))
    if (editing.value?.key === p.key) editing.value = null
    toast.success(t('plans.saved', { plan: name(saved) }))
  } catch (e) {
    if (editing.value?.key !== p.key) toast.error(`${name(p)}: ${t('errors.generic')}`)
    else if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) error.value = t('actions.unsure')
    else if (e instanceof ApiError) {
      const key = planErrorKey(e.problem)
      error.value = key ? t(key) : (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic'))
    } else {
      error.value = t('errors.generic')
    }
  } finally {
    busy.value = false
  }
}
const annualNow = computed(() => { const m = parseMinorUnits(form.monthly_price ?? '', PLAN_BOUNDS.monthly_price[1]); const d = Number(form.annual_discount_percent); return m !== null && d >= 0 && d <= 100 ? annualPrice(m, d) : null })
</script>

<template>
  <UiFrame :title="t('nav.plans')">
    <template #topbar><HqSub>{{ t('plans.sub') }}</HqSub><UiButton class="ms-auto" size="sm" variant="secondary" to="/plans/features">{{ t('pf.title') }}</UiButton></template>
    <HqStrip tone="neutral" icon="clock">{{ t('plans.rule') }}</HqStrip>
    <div class="flex flex-col gap-4 px-gutter py-5">
      <HqCard :title="t('plans.listTitle')" :sub="totals ? [t('plans.totals', { n: n(totals.workspaces) }, totals.workspaces), ...(revenue(totals.monthly_revenue) ? [t('plans.revenue', { amount: revenue(totals.monthly_revenue) })] : [])].join(' · ') : undefined" flush>
        <div class="min-w-0">
          <HqTable :caption="t('nav.plans')" :columns="columns" :rows="plans" row-key="key" :stack-below="1000" :current="editing?.key" :loading="loading && !plans.length" :error="failed && !plans.length" :skeleton-rows="3" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="name(row)" :lines="[[row.key, t('plans.version', { v: n(row.version) })], `${money(row.monthly_price)} · ${t('plans.yearly', { price: money(row.annual_price), pct: n(row.annual_discount_percent) })}`, OTHER_CURRENCIES.filter((c) => row.prices?.[c]).map((c) => priceIn(row, c)), [`${t('plans.columns.bundle')}: ${n(row.included_orders)}`, t('plans.overage', { price: money(row.overage_price) })], t('plans.seatsNumbers', { seats: n(row.seats), numbers: n(row.numbers) }), `${t('plans.columns.broadcast')}: ${n(row.daily_broadcast_limit)}`, [count('workspaces', people(row)), revenue(row.monthly_revenue)]]"><template #end><UiChip :tone="row.active ? 'ok' : 'mute'">{{ t(row.active ? 'plans.onSaleShort' : 'plans.hidden') }}</UiChip></template><UiButton size="sm" variant="secondary" :aria-label="`${t('plans.edit')} · ${name(row)}`" @click="edit(row)">{{ t('plans.edit') }}</UiButton></HqRow></template>
            <template #cell-plan="{ row }">
              <span class="font-semibold"><bdi>{{ name(row) }}</bdi></span>
              <span class="block text-caption font-normal text-muted"><bdi dir="ltr" class="font-mono">{{ row.key }}</bdi> · {{ t('plans.version', { v: n(row.version) }) }}</span>
            </template>
            <template #cell-price="{ row }"><bdi class="font-semibold whitespace-nowrap">{{ money(row.monthly_price) }}</bdi><span class="block text-caption text-muted">{{ t('plans.yearly', { price: money(row.annual_price), pct: n(row.annual_discount_percent) }) }}</span></template>
            <template v-for="c in OTHER_CURRENCIES" :key="c" #[`cell-price-${c}`]="{ row }"><bdi class="whitespace-nowrap">{{ priceIn(row, c) }}</bdi></template>
            <template #cell-bundle="{ row }">{{ n(row.included_orders) }}<span class="block text-caption text-muted">{{ t('plans.overage', { price: money(row.overage_price) }) }}</span></template>
            <template #cell-people="{ row }">{{ t('plans.seatsNumbers', { seats: n(row.seats), numbers: n(row.numbers) }) }}</template>
            <template #cell-broadcast="{ row }"><bdi>{{ n(row.daily_broadcast_limit) }}</bdi></template>
            <template #cell-workspaces="{ row }">{{ n(people(row)) }}<span v-if="revenue(row.monthly_revenue)" class="block text-caption text-muted"><bdi>{{ revenue(row.monthly_revenue) }}</bdi></span></template>
            <template #cell-state="{ row }"><UiChip :tone="row.active ? 'ok' : 'mute'">{{ t(row.active ? 'plans.onSaleShort' : 'plans.hidden') }}</UiChip></template>
            <template #cell-actions="{ row }"><UiButton size="sm" variant="secondary" :aria-label="`${t('plans.edit')} · ${name(row)}`" @click="edit(row)">{{ t('plans.edit') }}</UiButton></template>
            <template #empty><UiEmptyState icon="tag" :title="t('plans.empty')" /></template>
            <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load" /></template>
          </HqTable>
        </div>
        <template #footer>{{ t('plans.currencies') }}</template>
      </HqCard>
      <div ref="editor">
      <component :is="shell" v-if="!desk || editing" v-bind="shellProps">
      <div v-if="editing" class="grid gap-4">
        <UiAlert v-if="!desk" tone="info">{{ t('plans.rule') }}</UiAlert>

        <form v-if="!pending" id="plan-form" class="grid gap-4 sm:grid-cols-2 desk:grid-cols-4" novalidate @submit.prevent="review">
          <UiInput v-model="form.name_ar" :label="t('plans.fields.name_ar')" :error="err('name_ar')" dir="rtl" maxlength="60" />
          <UiInput v-model="form.name_en" :label="t('plans.fields.name_en')" :error="err('name_en')" dir="ltr" maxlength="60" />
          <UiInput v-model="form.monthly_price" :label="t('plans.fields.monthly_price')" :suffix="currencyLabel('EGP', locale)" inputmode="decimal" :error="err('monthly_price')" dir="ltr" />
          <UiInput v-model="form.annual_discount_percent" :label="t('plans.fields.annual_discount_percent')" suffix="%" inputmode="numeric" :error="err('annual_discount_percent')" dir="ltr" />
          <p v-if="annualNow !== null" class="text-caption text-muted sm:col-span-2">{{ t('plans.annualNow', { price: money(annualNow) }) }}</p>
          <fieldset class="grid gap-3 sm:col-span-2 desk:row-span-3">
            <legend class="mb-1.5 font-medium">{{ t('plans.other') }}</legend>
            <div v-for="c in OTHER_CURRENCIES" :key="c" class="grid grid-cols-2 gap-3">
              <UiInput v-model="prices[c].monthly" :label="t('plans.monthlyIn', { currency: currencyLabel(c, locale) })" :suffix="currencyLabel(c, locale)" inputmode="decimal" dir="ltr" :error="badPrices.includes(c) ? t('plans.invalid.price') : undefined" />
              <UiInput v-model="prices[c].overage" :label="t('plans.overageIn', { currency: currencyLabel(c, locale) })" :suffix="currencyLabel(c, locale)" inputmode="decimal" dir="ltr" />
            </div>
            <p class="text-caption text-muted">{{ t('plans.otherHint') }}</p>
          </fieldset>
          <UiInput v-model="form.included_orders" :label="t('plans.fields.included_orders')" inputmode="numeric" :error="err('included_orders')" dir="ltr" />
          <UiInput v-model="form.overage_price" :label="t('plans.fields.overage_price')" :suffix="currencyLabel('EGP', locale)" inputmode="decimal" :error="err('overage_price')" dir="ltr" />
          <UiInput v-model="form.seats" :label="t('plans.fields.seats')" inputmode="numeric" :error="err('seats')" dir="ltr" />
          <UiInput v-model="form.numbers" :label="t('plans.fields.numbers')" inputmode="numeric" :error="err('numbers')" dir="ltr" />
          <UiInput v-model="form.daily_broadcast_limit" :label="t('plans.fields.daily_broadcast_limit')" :hint="t('plans.broadcastHint')" inputmode="numeric" :error="err('daily_broadcast_limit')" dir="ltr" />
          <UiInput v-model="form.sort_order" :label="t('plans.fields.sort_order')" :hint="t('plans.sortHint')" inputmode="numeric" :error="err('sort_order')" dir="ltr" />
          <div class="sm:col-span-2"><UiSwitch v-model="form.active" :label="t('plans.fields.active')" :description="t('plans.activeHint')" /></div>
          <div class="sm:col-span-2"><UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" :error="err('reason')" /></div>
          <UiAlert v-if="unchanged" tone="warning" live="polite" class="sm:col-span-2">{{ t('plans.noChanges') }}</UiAlert>
        </form>

        <section v-else :aria-label="t('plans.confirmTitle')">
          <h3 class="font-semibold">{{ t('plans.confirmTitle') }}</h3>
          <dl class="mt-2 divide-y divide-line rounded-card border border-line">
            <div v-for="d in diff" :key="d.field" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2.5">
              <dt class="text-muted">{{ t(`plans.fields.${d.field}`) }}</dt>
              <dd class="flex flex-wrap items-baseline gap-2">
                <bdi class="text-muted line-through">{{ fieldText(d.field, d.before) }}</bdi>
                <UiIcon name="arrowEnd" :size="14" />
                <bdi class="font-semibold">{{ fieldText(d.field, d.after) }}</bdi>
              </dd>
            </div>
            <div v-for="p in priceDiff" :key="p.currency" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2.5">
              <dt class="text-muted">{{ t('plans.priceIn', { currency: currencyLabel(p.currency, locale) }) }}</dt>
              <dd class="flex flex-wrap items-baseline gap-2"><bdi class="text-muted line-through">{{ p.before }}</bdi><UiIcon name="arrowEnd" :size="14" /><bdi class="font-semibold">{{ p.after }}</bdi></dd>
            </div>
            <div v-if="yearly" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2.5">
              <dt class="text-muted">{{ t('plans.yearlyPrice') }}</dt>
              <dd class="flex flex-wrap items-baseline gap-2">
                <bdi class="text-muted line-through">{{ money(yearly.before) }}</bdi>
                <UiIcon name="arrowEnd" :size="14" />
                <bdi class="font-semibold">{{ money(yearly.after) }}</bdi>
              </dd>
            </div>
          </dl>
          <p class="mt-3 text-caption text-muted">{{ t('plans.confirmHint') }}</p>
          <p class="mt-1 text-caption text-muted">{{ t('plans.reasonLine', { reason: pending.body.reason }) }}</p>
        </section>
        <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      </div>
      <template #footer>
        <template v-if="!pending">
          <UiButton variant="ghost" @click="open = false">{{ t('workspace.cancel') }}</UiButton>
          <UiButton type="submit" form="plan-form">{{ t('plans.review') }}</UiButton>
        </template>
        <template v-else>
          <UiButton variant="ghost" :disabled="busy" @click="pending = null">{{ t('plans.back') }}</UiButton>
          <UiButton :loading="busy" @click="save">{{ t('plans.save') }}</UiButton>
        </template>
      </template>
      </component>
      </div>
    </div>
  </UiFrame>
</template>
