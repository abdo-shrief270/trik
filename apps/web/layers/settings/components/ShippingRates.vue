<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { components } from '~/types/api'
import { gramsToKg, kgToGrams, sortRates, type ShippingRate } from '../utils/shipping'

/** S16, the delivery rates (#122): what Trik quotes in chat and adds to orders made in Trik. */
const weight = defineModel<string>('weight', { required: true })
const props = defineProps<{ rates: ShippingRate[]; loading: boolean; error: string | null; current?: string; canManage: boolean; saving: string | null }>()
const emit = defineEmits<{ open: [rate: ShippingRate | null]; toggle: [rate: ShippingRate, on: boolean]; remove: [rate: ShippingRate]; retry: [] }>()
const { t, locale } = useI18n()
const governorates = useGovernorates()
type District = components['schemas']['District']

// names of the districts that have a rate (one request per governorate)
const districts = ref<Record<string, District>>({})
const asked = new Set<string>()
watch(() => props.rates, async (rates) => {
  const missing = [...new Set(rates.flatMap((r) => (r.district && r.governorate && !asked.has(r.governorate) ? [r.governorate] : [])))]
  missing.forEach((g) => asked.add(g))
  await Promise.all(missing.map(async (governorate) => {
    try {
      const list = (await call(useApi().GET('/addresses/districts', { params: { query: { governorate } } }))).data ?? []
      districts.value = { ...districts.value, ...Object.fromEntries(list.map((d) => [d.code ?? '', d])) }
    } catch { asked.delete(governorate) }
  }))
}, { immediate: true })
const districtName = (code: string) => { const d = districts.value[code]; return (locale.value === 'ar' ? d?.name_ar : d?.name_en) ?? code }
const place = (r: ShippingRate) => (r.district ? districtName(r.district) : r.governorate ? governorates.nameOf(r.governorate) ?? r.governorate : t('rates.everywhere'))
const kind = (r: ShippingRate) => (r.district ? t('rates.districtOf', { place: governorates.nameOf(r.governorate) ?? '' }) : r.governorate ? t('rates.governorate') : t('rates.fallback'))
const rows = computed(() => sortRates(props.rates, place))
const search = ref('')
const shown = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return q ? rows.value.filter((r) => `${place(r)} ${r.name ?? ''} ${kind(r)}`.toLocaleLowerCase().includes(q)) : rows.value
})
const { currency } = useWorkspaceSettings()
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const daysText = (r: ShippingRate) => (r.min_days === r.max_days ? formatNumber(r.min_days, locale.value) : t('rates.toDays', { a: r.min_days, b: r.max_days }))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'place', label: t('rates.place'), primary: true }, { id: 'name', label: t('rates.name') }, { id: 'fee', phone: 'end', label: t('rates.fee'), numeric: true }, { id: 'covers', phone: 'line', phoneLabel: true, label: t('rates.coversShort'), numeric: true },
  { id: 'extra', phone: 'line', phoneLabel: true, label: t('rates.extraShort'), numeric: true }, { id: 'free', phone: 'line', phoneLabel: true, label: t('rates.freeShort'), numeric: true }, { id: 'days', phone: 'line', phoneLabel: true, label: t('rates.daysHead'), numeric: true }, { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
  ...(props.canManage ? [{ id: 'actions', phone: 'none' as const, label: t('rates.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
const weightBad = computed(() => !props.loading && !props.error && (!/^\d+$/.test(String(weight.value).trim()) || kgToGrams(String(Number(weight.value) / 1000)) === null))
</script>

<template>
  <SettingsCard id="rates" :title="t('rates.title')" :description="t('rates.sub')">
    <template v-if="canManage" #actions><UiButton size="sm" variant="secondary" data-new-rate @click="emit('open', null)"><UiIcon name="plus" :size="14" />{{ t('rates.new') }}</UiButton></template>
    <SettingsRow :label="t('rates.defaultWeight')" :hint="t('rates.defaultWeightHint')" auto>
      <UiInput v-model="weight" class="w-full md:w-32" type="number" inputmode="numeric" min="0" max="1000000" dir="ltr" :label="t('rates.defaultWeight')" hide-label :suffix="t('rates.gram')" :error="weightBad ? t('rates.errors.grams') : undefined" :disabled="!canManage" />
    </SettingsRow>
    <div v-if="rates.length > 12" class="px-4 py-2.5"><UiSearchField v-model="search" class="w-full md:w-72" :label="t('rates.search')" :placeholder="t('rates.search')" /></div>
    <SettingsTable :caption="t('rates.title')" :columns="columns" :rows="shown" :stack-below="700" clickable :current="current" :loading="loading && !rates.length" :error="!!error" :skeleton-rows="4" @row-click="emit('open', $event)">
      <template #cell-place="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-rate @click="emit('open', row)"><bdi>{{ place(row) }}</bdi></button><span class="block text-caption font-normal text-muted">{{ kind(row) }}</span></template>
      <template #cell-name="{ row }"><bdi>{{ row.name || '—' }}</bdi></template>
      <template #cell-fee="{ row }"><bdi>{{ money(row.base_fee) }}</bdi></template>
      <template #cell-covers="{ row }"><bdi>{{ gramsToKg(row.included_grams) }} {{ t('rates.kg') }}</bdi></template>
      <template #cell-extra="{ row }"><bdi>{{ money(row.per_kg_fee) }}</bdi></template>
      <template #cell-free="{ row }"><bdi v-if="row.free_over !== null">{{ money(row.free_over) }}</bdi><span v-else class="text-muted">{{ t('rates.never') }}</span></template>
      <template #cell-days="{ row }">{{ daysText(row) }}</template>
      <template #cell-on="{ row }"><UiSwitch :model-value="row.active" :label="t('rates.onOne', { place: place(row) })" hide-label :disabled="!canManage" :loading="saving === row.id" @update:model-value="emit('toggle', row, $event)" /></template>
      <template #cell-actions="{ row }"><UiButton icon="trash" size="sm" variant="ghost" :label="t('rates.deleteOne', { place: place(row) })" @click="emit('remove', row)" /></template>
      <template #empty>
        <UiEmptyState v-if="search" variant="filtered" compact :title="t('rates.noMatch')"><UiButton size="sm" variant="secondary" @click="search = ''">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
        <UiEmptyState v-else compact icon="truck" :title="t('rates.empty')" :body="t('rates.emptyBody')"><UiButton v-if="canManage" size="sm" @click="emit('open', null)">{{ t('rates.new') }}</UiButton></UiEmptyState>
      </template>
      <template #error><UiErrorState compact :message="error ?? ''" @retry="emit('retry')" /></template>
    </SettingsTable>
    <template v-if="rates.length" #footer>{{ t('rates.count', { n: formatNumber(rates.length, locale), max: 500 }) }}</template>
  </SettingsCard>
</template>
