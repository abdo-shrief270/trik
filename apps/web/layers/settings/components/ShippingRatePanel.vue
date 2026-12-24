<script setup lang="ts">
import type { components } from '~/types/api'
import { kgToGrams, rateBody, rateForm, validateRate, type RateErrors, type ShippingRate } from '../utils/shipping'

/** S16's end panel: one delivery rate (#122) and, under it, "Try a quote" with the rates as they are saved now. */
const props = defineProps<{ rate: ShippingRate | null; mayEdit: boolean; defaultWeight: number }>()
const emit = defineEmits<{ close: []; saved: [rate: ShippingRate]; remove: [rate: ShippingRate]; dirty: [boolean] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const governorates = useGovernorates()
type District = components['schemas']['District']

const { currency, currencyKnown } = useWorkspaceSettings()
const form = ref(rateForm(props.rate, currency.value))
const original = ref(JSON.stringify(form.value))
const dirty = computed(() => JSON.stringify(form.value) !== original.value)
// the amounts are written with the currency's decimals: once it is known
watch(currency, (c) => { if (!dirty.value) { form.value = rateForm(props.rate, c); original.value = JSON.stringify(form.value) } })
watch(dirty, (v) => emit('dirty', v))
const errors = ref<RateErrors>({})
const err = (k: keyof RateErrors) => (errors.value[k] ? t(`rates.errors.${errors.value[k]}`) : undefined)

const districts = ref<District[]>([])
async function loadDistricts(governorate: string): Promise<District[]> {
  if (!governorate) return []
  try { return (await call(useApi().GET('/addresses/districts', { params: { query: { governorate } } }))).data ?? [] } catch { return [] }
}
watch(() => form.value.governorate, async (g, before) => {
  if (before !== undefined && g !== before) form.value.district = ''
  districts.value = []
  const list = await loadDistricts(g)
  if (g === form.value.governorate) districts.value = list
}, { immediate: true })
const nameOf = (d: District) => (locale.value === 'ar' ? d.name_ar : d.name_en) ?? d.code ?? ''
const placeOptions = computed(() => {
  const g = props.rate?.governorate
  const known = governorates.options.value
  return [{ value: '', label: t('rates.everywhere') }, ...(g && !known.some((o) => o.value === g) ? [{ value: g, label: g }] : []), ...known]
})
const districtOptions = computed(() => {
  const d = props.rate?.district
  const list = districts.value.map((x) => ({ value: x.code ?? '', label: nameOf(x) }))
  return [{ value: '', label: t('rates.wholeGovernorate') }, ...(d && form.value.governorate === props.rate?.governorate && !list.some((o) => o.value === d) ? [{ value: d, label: d }] : []), ...list]
})

const { busy, run, message } = useSettingsAction()
const problem = ref('')
const once = inWorkspaceOnce()
async function save() {
  errors.value = validateRate(form.value, currency.value)
  problem.value = ''
  if (Object.keys(errors.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    const all = rateBody(form.value, currency.value)
    const res = props.rate
      ? await call(useApi().PATCH('/selling/shipping-rates/{rate}', { params: { ...inWorkspace(), path: { rate: props.rate.id } }, body: onlyChanges(rateBody(rateForm(props.rate, currency.value), currency.value), all) as typeof all })) // the row's switch may have been used since
      : await call(useApi().POST('/selling/shipping-rates', { params: once, body: all }))
    emit('dirty', false)
    emit('saved', res.data)
  }, t('rates.saved'), (e) => {
    problem.value = e instanceof ApiError && e.code === 'shipping-rate-exists' ? t('rates.errors.exists') : message(e)
    return true
  })
}

// ---- try a quote
const quote = reactive({ governorate: props.rate?.governorate ?? 'C', weight: String((props.defaultWeight || 500) / 1000), subtotal: '' })
const answer = ref<components['schemas']['ShippingQuote'] | null>(null)
const quoteProblem = ref('')
watch(quote, () => { answer.value = null })
async function tryQuote() {
  quoteProblem.value = ''
  const grams = kgToGrams(quote.weight)
  const subtotal = quote.subtotal.trim() ? parseMinorUnits(quote.subtotal, undefined, currency.value) : 0
  if (grams === null || subtotal === null) { quoteProblem.value = t(grams === null ? 'rates.errors.weight' : 'rates.errors.money'); return }
  await run('quote', async () => {
    const district = quote.governorate === form.value.governorate ? form.value.district : ''
    answer.value = (await call(useApi().POST('/selling/shipping/quote', { params: inWorkspace(), body: { governorate: quote.governorate, ...(district ? { area: district } : {}), weight_grams: grams, subtotal } }))).data
  }, undefined, (e) => { quoteProblem.value = message(e); return true })
}
const answerText = computed(() => {
  const a = answer.value
  if (!a) return ''
  if (!a.quoted) return t('rates.quote.none')
  const time = a.min_days == null || a.max_days == null ? '' : daysText(a.min_days, a.max_days)
  return [a.free ? t('rates.quote.free') : formatMoney({ amount: a.fee, currency: currency.value }, locale.value), time].filter(Boolean).join(' · ')
})
const daysText = (a: number, b: number) => (a === b ? dayCount(t, a, locale.value) : t('rates.daysRange', { a, b }))
</script>

<template>
  <UiEndPanel :title="rate ? rate.name || governorates.nameOf(rate.governorate) || t('rates.everywhere') : t('rates.new')" :subtitle="rate ? t(`rates.kind.${rate.district ? 'district' : rate.governorate ? 'governorate' : 'everywhere'}`) : undefined" @close="emit('close')">
    <CurrencyNotice />
    <SettingsCard :title="t('rates.rate')" :level="3" padded>
      <form id="rate-form" novalidate @submit.prevent="save">
        <fieldset :disabled="!mayEdit || !currencyKnown" class="flex flex-col gap-3">
          <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
          <UiSelect v-model="form.governorate" :label="t('rates.governorate')" :options="placeOptions" />
          <UiSelect v-if="form.governorate" v-model="form.district" :label="t('rates.district')" :options="districtOptions" />
          <UiInput v-model="form.name" :label="t('rates.name')" :hint="t('rates.nameHint')" maxlength="60" dir="auto" />
          <div class="grid grid-cols-2 gap-3">
            <UiInput v-model="form.fee" :label="t('rates.fee')" :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" required :error="err('fee')" />
            <UiInput v-model="form.includedKg" :label="t('rates.covers')" :suffix="t('rates.kg')" inputmode="decimal" dir="ltr" :error="err('includedKg')" />
            <UiInput v-model="form.perKg" :label="t('rates.extra')" :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="err('perKg')" />
            <UiInput v-model="form.freeOver" :label="t('rates.free')" :prefix="currencyLabel(currency, locale)" :placeholder="t('rates.never')" inputmode="decimal" dir="ltr" :error="err('freeOver')" />
            <UiInput v-model="form.minDays" :label="t('rates.fastest')" :suffix="t('rates.dayUnit')" inputmode="numeric" dir="ltr" :error="err('minDays')" />
            <UiInput v-model="form.maxDays" :label="t('rates.slowest')" :suffix="t('rates.dayUnit')" inputmode="numeric" dir="ltr" :error="err('maxDays')" />
          </div>
        </fieldset>
      </form>
    </SettingsCard>
    <SettingsCard v-if="can('selling.carts.manage')" :title="t('rates.quote.title')" :description="dirty ? t('rates.quote.savedOnly') : undefined" :level="3" padded>
      <form class="flex flex-col gap-3" novalidate @submit.prevent="tryQuote">
        <UiSelect v-model="quote.governorate" :label="t('rates.quote.to')" :options="governorates.options.value" />
        <div class="grid grid-cols-2 gap-3">
          <UiInput v-model="quote.weight" :label="t('rates.quote.weight')" :suffix="t('rates.kg')" inputmode="decimal" dir="ltr" />
          <UiInput v-model="quote.subtotal" :label="t('rates.quote.subtotal')" :prefix="currencyLabel(currency, locale)" placeholder="0" inputmode="decimal" dir="ltr" :disabled="!currencyKnown" />
        </div>
        <UiButton size="sm" variant="secondary" type="submit" :disabled="!currencyKnown" :loading="busy === 'quote'">{{ t('rates.quote.run') }}</UiButton>
        <p v-if="quoteProblem" class="text-caption text-danger" role="alert">{{ quoteProblem }}</p>
        <p v-else-if="answer" class="rounded-control px-3 py-2 text-caption font-medium" :class="answer.quoted ? 'bg-success-bg text-success' : 'bg-warning-bg text-warning'" role="status" data-quote><bdi>{{ answerText }}</bdi></p>
      </form>
    </SettingsCard>
    <template v-if="mayEdit" #footer>
      <UiButton size="sm" type="submit" form="rate-form" :disabled="(!!rate && !dirty) || !currencyKnown" :loading="busy === 'save'">{{ t('rates.save') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="rate" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('remove', rate)">{{ t('settingsUi.delete') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
