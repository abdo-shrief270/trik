<script setup lang="ts">
import { annualPrice, planChanges, planDiff, planErrorKey, planFieldText, planForm, type AdminPlan, type PlanBody, type PlanField, type PlanForm } from '~/utils/plans'

/**
 * Plans and prices (owner staff, `platform.plans.manage`): the catalogue sellers choose from, and an edit drawer. A
 * change applies to new subscriptions and renewals, never to a running term (the API keeps each subscription's
 * terms). Saving shows what changes first (before → after), then needs a reason and a fresh code (adminCall asks).
 */
const { t, locale } = useI18n()
const api = useAdminApi()
const toast = useToast()
useHead({ title: () => `${t('nav.plans')} · Trik admin` })

const plans = ref<AdminPlan[]>([])
const loading = ref(true)
const failed = ref(false)
async function load() {
  loading.value = true
  try {
    plans.value = (await adminCall(() => api.GET('/admin/billing/plans'))).data
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const n = (v: number) => formatNumber(v, locale.value)
const money = (v: number) => hqMoney(v, locale.value)
const name = (p: AdminPlan) => (locale.value === 'ar' ? p.names.ar : p.names.en)
const columns = computed<HqColumn[]>(() => [
  { id: 'plan', label: t('plans.columns.plan'), primary: true },
  { id: 'price', label: t('plans.columns.price') },
  { id: 'bundle', label: t('plans.columns.bundle') },
  { id: 'people', label: t('plans.columns.people') },
  { id: 'broadcast', label: t('plans.columns.broadcast'), numeric: true },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])

// the edit drawer: the form, then the confirm step with the changes
const editing = ref<AdminPlan | null>(null)
const open = computed({ get: () => editing.value !== null, set: (v: boolean) => { if (!v) editing.value = null } })
const form = reactive<PlanForm>({} as PlanForm)
const invalid = ref<(PlanField | 'reason')[]>([])
const pending = ref<{ body: PlanBody; changed: PlanField[] } | null>(null)
const busy = ref(false)
const error = ref<string | null>(null)
const unchanged = ref(false)
const err = (f: PlanField | 'reason') => (invalid.value.includes(f) ? t(`plans.invalid.${f}`) : undefined)

function edit(p: AdminPlan) {
  Object.assign(form, planForm(p))
  invalid.value = []
  pending.value = null
  error.value = null
  unchanged.value = false
  editing.value = p
}
function review() {
  if (!editing.value) return
  const built = planChanges(editing.value, form)
  error.value = null
  if (!built.ok) return void (invalid.value = built.fields)
  invalid.value = []
  unchanged.value = built.changed.length === 0
  if (!unchanged.value) pending.value = { body: built.body, changed: built.changed }
}
const diff = computed(() => (editing.value && pending.value ? planDiff(editing.value, pending.value.body, pending.value.changed) : []))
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
  busy.value = true
  error.value = null
  try {
    const saved = (await adminCall(() => api.PATCH('/admin/billing/plans/{plan}', { params: { path: { plan: p.key } }, body: pending.value!.body }))).data
    plans.value = plans.value.map((x) => (x.key === saved.key ? saved : x))
    editing.value = null
    toast.success(t('plans.saved', { plan: name(saved) }))
  } catch (e) {
    if (e instanceof ApiError) {
      const key = planErrorKey(e.problem)
      error.value = key ? t(key) : (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic'))
    } else {
      error.value = t('errors.generic')
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.plans')" :subtitle="t('plans.sub')" />
    <UiAlert tone="info" class="mb-4">{{ t('plans.rule') }}</UiAlert>

    <UiTable :caption="t('nav.plans')" :columns="columns" :rows="plans" row-key="key" stack :loading="loading && !plans.length" :error="failed && !plans.length" :skeleton-rows="3">
      <template #cell-plan="{ row }">
        <span class="font-semibold"><bdi>{{ name(row) }}</bdi></span>
        <UiBadge v-if="!row.active" tone="neutral" class="ms-2">{{ t('plans.hidden') }}</UiBadge>
        <span class="block text-caption font-normal text-muted"><bdi dir="ltr" class="font-mono">{{ row.key }}</bdi> · {{ t('plans.version', { v: n(row.version) }) }}</span>
      </template>
      <template #cell-price="{ row }">
        <bdi class="font-semibold">{{ money(row.monthly_price) }}</bdi> {{ t('plans.perMonth') }}
        <span class="block text-caption text-muted">{{ t('plans.yearly', { price: money(row.annual_price), pct: n(row.annual_discount_percent) }) }}</span>
      </template>
      <template #cell-bundle="{ row }">
        {{ t('plans.orders', { n: n(row.included_orders) }) }}
        <span class="block text-caption text-muted">{{ t('plans.overage', { price: money(row.overage_price) }) }}</span>
      </template>
      <template #cell-people="{ row }">{{ t('plans.seatsNumbers', { seats: n(row.seats), numbers: n(row.numbers) }) }}</template>
      <template #cell-broadcast="{ row }"><bdi>{{ n(row.daily_broadcast_limit) }}</bdi></template>
      <template #cell-actions="{ row }">
        <UiButton size="sm" variant="ghost" :aria-label="`${t('plans.edit')} · ${name(row)}`" @click="edit(row)">{{ t('plans.edit') }}</UiButton>
      </template>
      <template #empty><UiEmptyState icon="tag" :title="t('plans.empty')" /></template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load" /></template>
    </UiTable>

    <UiSheet v-model="open" :title="editing ? t('plans.editTitle', { plan: name(editing) }) : ''">
      <div v-if="editing" class="grid gap-4">
        <UiAlert tone="info">{{ t('plans.rule') }}</UiAlert>

        <form v-if="!pending" id="plan-form" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="review">
          <UiInput v-model="form.name_ar" :label="t('plans.fields.name_ar')" :error="err('name_ar')" dir="rtl" maxlength="60" />
          <UiInput v-model="form.name_en" :label="t('plans.fields.name_en')" :error="err('name_en')" dir="ltr" maxlength="60" />
          <UiInput v-model="form.monthly_price" :label="t('plans.fields.monthly_price')" suffix="EGP" inputmode="decimal" :error="err('monthly_price')" dir="ltr" />
          <UiInput v-model="form.annual_discount_percent" :label="t('plans.fields.annual_discount_percent')" suffix="%" inputmode="numeric" :error="err('annual_discount_percent')" dir="ltr" />
          <UiInput v-model="form.included_orders" :label="t('plans.fields.included_orders')" inputmode="numeric" :error="err('included_orders')" dir="ltr" />
          <UiInput v-model="form.overage_price" :label="t('plans.fields.overage_price')" suffix="EGP" inputmode="decimal" :error="err('overage_price')" dir="ltr" />
          <UiInput v-model="form.seats" :label="t('plans.fields.seats')" inputmode="numeric" :error="err('seats')" dir="ltr" />
          <UiInput v-model="form.numbers" :label="t('plans.fields.numbers')" inputmode="numeric" :error="err('numbers')" dir="ltr" />
          <UiInput v-model="form.daily_broadcast_limit" :label="t('plans.fields.daily_broadcast_limit')" :hint="t('plans.broadcastHint')" inputmode="numeric" :error="err('daily_broadcast_limit')" dir="ltr" />
          <UiInput v-model="form.sort_order" :label="t('plans.fields.sort_order')" :hint="t('plans.sortHint')" inputmode="numeric" :error="err('sort_order')" dir="ltr" />
          <div class="sm:col-span-2"><UiSwitch v-model="form.active" :label="t('plans.fields.active')" :description="t('plans.activeHint')" /></div>
          <div class="sm:col-span-2"><UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" :error="err('reason')" /></div>
          <UiAlert v-if="unchanged" tone="warning" live="polite" class="sm:col-span-2">{{ t('plans.noChanges') }}</UiAlert>
        </form>

        <section v-else :aria-label="t('plans.confirmTitle')">
          <h3 class="text-sm font-semibold">{{ t('plans.confirmTitle') }}</h3>
          <dl class="mt-2 divide-y divide-line rounded-card border border-line">
            <div v-for="d in diff" :key="d.field" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2.5">
              <dt class="text-muted">{{ t(`plans.fields.${d.field}`) }}</dt>
              <dd class="flex flex-wrap items-baseline gap-2">
                <bdi class="text-muted line-through">{{ fieldText(d.field, d.before) }}</bdi>
                <UiIcon name="arrowStart" :size="14" class="rotate-180" />
                <bdi class="font-semibold">{{ fieldText(d.field, d.after) }}</bdi>
              </dd>
            </div>
            <div v-if="yearly" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2.5">
              <dt class="text-muted">{{ t('plans.yearlyPrice') }}</dt>
              <dd class="flex flex-wrap items-baseline gap-2">
                <bdi class="text-muted line-through">{{ money(yearly.before) }}</bdi>
                <UiIcon name="arrowStart" :size="14" class="rotate-180" />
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
    </UiSheet>
  </UiPage>
</template>
