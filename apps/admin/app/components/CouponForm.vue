<script setup lang="ts">
/** A new code (#292; H16): what it takes off, for how many invoices, who may use it. A reason and a fresh code. */
defineProps<{ plans: { key: string; name: string }[] }>()
const emit = defineEmits<{ created: [coupon: BillingCoupon] }>()
const { t } = useI18n()
const api = useAdminApi()
const toast = useToast()
const explain = (p: ApiProblem) => { const key = hqBillingErrorKey(p); return key ? t(key) : null }
const currency = ref('EGP')
const currencies = ['EGP', 'SAR', 'AED', 'USD'].map((c) => ({ value: c, label: c }))
const form = reactive<CouponForm>(emptyCoupon())
const invalid = ref<CouponField[]>([])
const busy = ref(false)
const error = ref<string | null>(null)
const err = (f: CouponField) => (invalid.value.includes(f) ? t(`billing.coupons.invalid.${f}`) : undefined)
function togglePlan(key: string, on: boolean) {
  form.plans = on ? [...new Set([...form.plans, key])] : form.plans.filter((k) => k !== key)
}
async function create() {
  if (busy.value) return
  // the picker's value is Cairo time: send the instant
  const built = couponBody(form, form.expires.trim() ? fromCairoInput(form.expires) : null)
  error.value = null
  if (!built.ok) return void (invalid.value = built.fields)
  invalid.value = []
  busy.value = true
  const body = { ...built.body, ...(form.kind === 'fixed' ? { currency: currency.value as 'EGP' } : {}) }
  try {
    const made = (await adminCall(() => api.POST('/admin/billing/coupons', { body }))).data
    Object.assign(form, emptyCoupon())
    emit('created', made)
    toast.success(t('billing.coupons.created', { code: made.code }))
  } catch (e) {
    error.value = e instanceof ApiError ? (explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    busy.value = false
  }
}

const kinds = computed(() => (['percent', 'fixed'] as const).map((k) => ({ value: k, label: t(`billing.coupons.form.kinds.${k}`) })))
const durations = computed(() => (['once', 'repeating', 'forever'] as const).map((d) => ({ value: d, label: t(`billing.coupons.durations.${d}`) })))
</script>

<template>
  <form class="flex flex-col gap-3" novalidate @submit.prevent="create">
    <UiInput v-model="form.code" :label="t('billing.coupons.code')" :hint="t('billing.coupons.form.codeHint')" :error="err('code')" dir="ltr" autocomplete="off" />
    <UiInput v-model="form.partner" :label="t('billing.coupons.form.partner')" :hint="t('billing.coupons.form.partnerHint')" dir="auto" />
    <div><p class="mb-1 font-medium">{{ t('billing.coupons.form.kind') }}</p><UiSegmented v-model="form.kind" :label="t('billing.coupons.form.kind')" :options="kinds" size="sm" /></div>
    <div class="grid gap-3" :class="form.kind === 'fixed' ? 'grid-cols-[minmax(0,1fr)_6rem]' : ''">
      <UiInput
        v-model="form.value" :label="t(form.kind === 'percent' ? 'billing.coupons.form.valuePercent' : 'billing.coupons.form.valueFixed')"
        :suffix="form.kind === 'percent' ? '%' : undefined" :inputmode="form.kind === 'percent' ? 'numeric' : 'decimal'" :error="err('value')" dir="ltr" autocomplete="off"
      />
      <UiSelect v-if="form.kind === 'fixed'" v-model="currency" :label="t('billing.currency')" :options="currencies" />
    </div>
    <UiSelect v-model="form.duration" :label="t('billing.coupons.form.duration')" :options="durations" />
    <UiInput v-if="form.duration === 'repeating'" v-model="form.months" :label="t('billing.coupons.form.months')" :hint="t('billing.coupons.form.monthsHint')" inputmode="numeric" :error="err('months')" dir="ltr" />
    <UiInput v-model="form.maxUses" :label="t('billing.coupons.form.maxUses')" :hint="t('billing.coupons.form.maxUsesHint')" inputmode="numeric" :error="err('maxUses')" dir="ltr" />
    <HqDateTimeField v-model="form.expires" :label="t('billing.coupons.form.expires')" :hint="t('billing.coupons.form.expiresHint')" :error="err('expires')" />
    <fieldset v-if="plans.length">
      <legend class="font-medium">{{ t('billing.coupons.form.plans') }}</legend>
      <div class="mt-1.5 grid grid-cols-2 gap-2.5"><UiCheckbox v-for="p in plans" :key="p.key" :model-value="form.plans.includes(p.key)" :label="p.name" @update:model-value="togglePlan(p.key, !!$event)" /></div>
      <p class="mt-1.5 text-caption text-muted">{{ t('billing.coupons.form.plansHint') }}</p>
    </fieldset>
    <UiInput v-model="form.reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" :error="err('reason')" dir="auto" />
    <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
    <UiButton type="submit" block :loading="busy">{{ t('billing.coupons.form.create') }}</UiButton>
  </form>
</template>
