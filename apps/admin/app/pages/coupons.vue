<script setup lang="ts">
import type { ActionInput } from '~/components/ActionDialog.vue'

/**
 * Partner and promotion codes (#292), for staff with `platform.billing.manage`: the list, a new code (percent or a
 * fixed amount off the plan price, for one invoice, a number of invoices or every invoice) and stopping one. Creating
 * and stopping need a reason and a fresh code (adminCall asks for it).
 */
const { t, te, locale } = useI18n()
const api = useAdminApi()
const toast = useToast()
useHead({ title: () => `${t('nav.coupons')} · Trik admin` })

const coupons = ref<BillingCoupon[]>([])
const loading = ref(true)
const failed = ref(false)
async function load() {
  loading.value = true
  try {
    coupons.value = (await adminCall(() => api.GET('/admin/billing/coupons'))).data
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
// the plans a code can be limited to (the public catalogue)
const plans = ref<{ key: string; name: string }[]>([])
onMounted(() => {
  void load()
  adminCall(() => api.GET('/billing/plans')).then((res) => { plans.value = res.data.map((p) => ({ key: p.key, name: p.name })) }).catch(() => {})
})

const n = (v: number) => formatNumber(v, locale.value)
const columns = computed<HqColumn[]>(() => [
  { id: 'code', label: t('billing.coupons.code'), primary: true },
  { id: 'state', label: t('billing.coupons.stateLabel') },
  { id: 'value', label: t('billing.coupons.value') },
  { id: 'uses', label: t('billing.coupons.uses'), numeric: true },
  { id: 'expires_at', label: t('billing.coupons.expires'), class: 'text-muted' },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const stateTone = { active: 'success', stopped: 'neutral', expired: 'neutral', usedUp: 'warning' } as const
const explain = (p: ApiProblem) => { const key = hqBillingErrorKey(p); return key ? t(key) : null }

// a new code
const creating = ref(false)
const form = reactive<CouponForm>(emptyCoupon())
const invalid = ref<CouponField[]>([])
const busy = ref(false)
const error = ref<string | null>(null)
const err = (f: CouponField) => (invalid.value.includes(f) ? t(`billing.coupons.invalid.${f}`) : undefined)
function start() {
  Object.assign(form, emptyCoupon())
  invalid.value = []
  error.value = null
  creating.value = true
}
function togglePlan(key: string, on: boolean) {
  form.plans = on ? [...new Set([...form.plans, key])] : form.plans.filter((k) => k !== key)
}
async function create() {
  if (busy.value) return
  // the picker's value is local time: send the instant
  const local = form.expires.trim() ? new Date(form.expires) : null
  const built = couponBody(form, local && !Number.isNaN(local.getTime()) ? local.toISOString() : null)
  error.value = null
  if (!built.ok) return void (invalid.value = built.fields)
  invalid.value = []
  busy.value = true
  try {
    const made = (await adminCall(() => api.POST('/admin/billing/coupons', { body: built.body }))).data
    coupons.value = [made, ...coupons.value]
    creating.value = false
    toast.success(t('billing.coupons.created', { code: made.code }))
  } catch (e) {
    error.value = e instanceof ApiError ? (explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    busy.value = false
  }
}

// stopping one
const dialog = ref<{ title: string; description: string; danger: boolean; run: (input: ActionInput) => Promise<void> } | null>(null)
function stop(c: BillingCoupon) {
  dialog.value = {
    title: t('billing.coupons.stop'),
    description: t('billing.coupons.stopHint', { code: c.code }),
    danger: true,
    run: async ({ reason }) => {
      const res = (await adminCall(() => api.POST('/admin/billing/coupons/{coupon}/deactivate', { params: { path: { coupon: c.id } }, body: { reason } }))).data
      coupons.value = coupons.value.map((x) => (x.id === res.id ? res : x))
      toast.success(t('billing.coupons.stopped', { code: c.code }))
    },
  }
}
const kinds = computed(() => (['percent', 'fixed'] as const).map((k) => ({ value: k, label: t(`billing.coupons.form.kinds.${k}`) })))
const durations = computed(() => (['once', 'repeating', 'forever'] as const).map((d) => ({ value: d, label: t(`billing.coupons.durations.${d}`) })))
const planName = (key: string) => plans.value.find((p) => p.key === key)?.name ?? key
const duration = (c: BillingCoupon) => (c.duration === 'repeating' ? t('billing.coupons.repeatingN', { n: n(c.duration_months ?? 0) }) : te(`billing.coupons.durations.${c.duration}`) ? t(`billing.coupons.durations.${c.duration}`) : c.duration)
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.coupons')" :subtitle="t('billing.coupons.sub')">
      <template #actions><UiButton size="sm" @click="start"><UiIcon name="plus" :size="16" />{{ t('billing.coupons.new') }}</UiButton></template>
    </UiPageHeader>

    <UiTable :caption="t('nav.coupons')" :columns="columns" :rows="coupons" stack :loading="loading && !coupons.length" :error="failed && !coupons.length" :skeleton-rows="4">
      <template #cell-code="{ row }">
        <bdi class="font-mono" dir="ltr">{{ row.code }}</bdi>
        <span v-if="row.partner" class="block text-caption font-normal text-muted" dir="auto">{{ row.partner }}</span>
      </template>
      <template #cell-state="{ row }"><UiBadge :tone="stateTone[couponState(row)]">{{ t(`billing.coupons.state.${couponState(row)}`) }}</UiBadge></template>
      <template #cell-value="{ row }">
        <bdi class="font-semibold">{{ couponValue(row, locale) }}</bdi> · {{ duration(row) }}
        <span class="block text-caption text-muted">{{ row.plans?.length ? row.plans.map(planName).join(' · ') : t('billing.coupons.allPlans') }}</span>
      </template>
      <template #cell-uses="{ row }"><bdi>{{ row.max_uses ? t('billing.coupons.usesOf', { used: n(row.used_count), max: n(row.max_uses) }) : n(row.used_count) }}</bdi></template>
      <template #cell-expires_at="{ row }">{{ row.expires_at ? dateTime(row.expires_at, locale) : t('billing.coupons.never') }}</template>
      <template #cell-actions="{ row }"><UiButton v-if="row.active" size="sm" variant="ghost" :aria-label="`${t('billing.coupons.stop')} · ${row.code}`" @click="stop(row)">{{ t('billing.coupons.stop') }}</UiButton></template>
      <template #empty><UiEmptyState icon="link" :title="t('billing.coupons.empty')" :body="t('billing.coupons.emptyBody')" /></template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load" /></template>
    </UiTable>

    <UiModal v-model="creating" :title="t('billing.coupons.form.title')" size="lg">
      <form id="coupon-form" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="create">
        <UiInput v-model="form.code" :label="t('billing.coupons.code')" :hint="t('billing.coupons.form.codeHint')" :error="err('code')" dir="ltr" autocomplete="off" />
        <UiInput v-model="form.partner" :label="t('billing.coupons.form.partner')" :hint="t('billing.coupons.form.partnerHint')" />
        <UiSelect v-model="form.kind" :label="t('billing.coupons.form.kind')" :options="kinds" />
        <UiInput
          v-model="form.value" :label="t(form.kind === 'percent' ? 'billing.coupons.form.valuePercent' : 'billing.coupons.form.valueFixed')"
          :suffix="form.kind === 'percent' ? '%' : 'EGP'" :inputmode="form.kind === 'percent' ? 'numeric' : 'decimal'" :error="err('value')" dir="ltr" autocomplete="off"
        />
        <UiSelect v-model="form.duration" :label="t('billing.coupons.form.duration')" :options="durations" />
        <UiInput v-if="form.duration === 'repeating'" v-model="form.months" :label="t('billing.coupons.form.months')" :hint="t('billing.coupons.form.monthsHint')" inputmode="numeric" :error="err('months')" dir="ltr" />
        <UiInput v-model="form.maxUses" :label="t('billing.coupons.form.maxUses')" :hint="t('billing.coupons.form.maxUsesHint')" inputmode="numeric" :error="err('maxUses')" dir="ltr" />
        <HqDateTimeField v-model="form.expires" :label="t('billing.coupons.form.expires')" :hint="t('billing.coupons.form.expiresHint')" :error="err('expires')" />
        <fieldset v-if="plans.length" class="sm:col-span-2">
          <legend class="text-sm font-semibold">{{ t('billing.coupons.form.plans') }}</legend>
          <p class="text-caption text-muted">{{ t('billing.coupons.form.plansHint') }}</p>
          <div class="mt-2 flex flex-wrap gap-x-6 gap-y-2">
            <UiCheckbox v-for="p in plans" :key="p.key" :model-value="form.plans.includes(p.key)" :label="p.name" @update:model-value="togglePlan(p.key, !!$event)" />
          </div>
        </fieldset>
        <div class="sm:col-span-2"><UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" :error="err('reason')" /></div>
        <UiAlert v-if="error" tone="danger" live="assertive" class="sm:col-span-2">{{ error }}</UiAlert>
      </form>
      <template #footer>
        <UiButton variant="ghost" @click="creating = false">{{ t('workspace.cancel') }}</UiButton>
        <UiButton type="submit" form="coupon-form" :loading="busy">{{ t('billing.coupons.form.create') }}</UiButton>
      </template>
    </UiModal>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
