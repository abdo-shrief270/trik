<script setup lang="ts">
import type { AddressForm } from '../utils/orders'
import { districtName, districtOptions, matchDistrict, type DistrictLike } from '../utils/address'

/**
 * Where an address is: the governorate, then the area from Trik's own list of it (GET /addresses/districts); an area that is
 * not in the list can be typed, with "did you mean" from the fuzzy search. Part of `AddressFields`, and by itself where only
 * the place is asked (the order form in a chat, for a place without a delivery rate, #112).
 */
const props = withDefaults(defineProps<{ missing?: readonly string[]; required?: boolean; wide?: boolean; pair?: boolean }>(), { missing: () => [], required: false, wide: false, pair: false })
const form = defineModel<AddressForm>({ required: true })
const { t, locale } = useI18n()
const governorates = useGovernorates()
const set = (patch: Partial<AddressForm>) => (form.value = { ...form.value, ...patch })
const requiredError = (k: string) => (props.missing.includes(k) ? t('create.err.required') : undefined)

const { districts, waiting } = useDistricts(() => form.value.governorate)
const governorate = computed({
  get: () => form.value.governorate,
  // A district belongs to its governorate: changing the governorate clears a district picked from the old list.
  set: (v: string) => set({ governorate: v, ...(v !== form.value.governorate && matchDistrict(form.value.area, districts.value) ? { area: '' } : {}) }),
})
const OTHER = '__other'
const other = ref(false)
const known = computed(() => matchDistrict(form.value.area, districts.value))
/** Nothing to pick from yet: the empty list stands there for a moment, rather than a text field that goes away again. */
const listing = computed(() => waiting.value && !form.value.area.trim() && !other.value)
const typing = computed(() => (!districts.value.length && !listing.value) || other.value || (!!form.value.area.trim() && !known.value))
const district = computed({
  get: () => (typing.value ? OTHER : known.value?.name_ar ?? ''),
  set: (v: string) => {
    other.value = v === OTHER
    if (v !== OTHER) set({ area: v })
  },
})
const area = computed({ get: () => form.value.area, set: (v: string) => set({ area: v }) })
const options = computed(() => [...districtOptions(districts.value, locale.value), { value: OTHER, label: t('orders.district.other') }])

// A typed area: "did you mean" from the fuzzy search (it may name another governorate: picking it sets both).
const suggestions = ref<DistrictLike[]>([])
let timer: ReturnType<typeof setTimeout> | undefined
let asked = 0
watch(() => (typing.value ? form.value.area.trim() : ''), (q) => {
  clearTimeout(timer)
  suggestions.value = []
  if (q.length < 2 || q.length > 60) return
  timer = setTimeout(async () => {
    const mine = ++asked
    try {
      const found = (await call(useApi().GET('/addresses/districts', { params: { query: { q } } }))).data ?? []
      if (mine !== asked) return
      const here = form.value.governorate
      suggestions.value = [...found].sort((a, b) => Number(b.governorate === here) - Number(a.governorate === here)).filter((d) => d.name_ar !== form.value.area.trim() || d.governorate !== here).slice(0, 4)
    } catch {
      // suggestions are a nicety
    }
  }, 300)
})
onBeforeUnmount(() => clearTimeout(timer))
function pick(d: DistrictLike) {
  other.value = false
  suggestions.value = []
  set({ governorate: d.governorate ?? form.value.governorate, area: d.name_ar ?? form.value.area })
}
/** The address was filled in from somewhere else: "another area" is no longer what somebody chose. */
defineExpose({ reset: () => (other.value = false) })
</script>

<template>
  <div class="grid gap-3" :class="[wide ? 'md:grid-cols-2' : '', pair ? 'grid-cols-2' : '']">
    <UiSelect v-model="governorate" :required="required" :label="t('board.governorate')" :options="[{ value: '', label: t('orders.chooseGovernorate') }, ...governorates.options.value]" :error="requiredError('governorate')" />
    <UiSelect
      v-if="districts.length || listing"
      v-model="district"
      :disabled="listing"
      :required="required"
      :label="t('orders.district.label')"
      :options="[{ value: '', label: t('orders.district.choose') }, ...options]"
      :error="typing ? undefined : requiredError('area')"
    />
    <div v-if="typing" :class="pair && districts.length ? 'col-span-2' : ''">
      <UiInput v-model="area" dir="auto" :required="required" :label="districts.length ? t('orders.district.type') : t('orders.area')" :hint="form.governorate ? undefined : t('orders.district.pickGovernorate')" :error="requiredError('area')" />
      <p v-if="suggestions.length" class="mt-2 flex flex-wrap items-center gap-1.5 text-caption text-muted">
        {{ t('orders.district.didYouMean') }}
        <button v-for="d in suggestions" :key="d.code" type="button" class="relative rounded-chip border border-line-strong bg-surface px-2.5 py-1 font-medium text-ink hit-44 hover:border-indigo hover:text-indigo" @click="pick(d)">
          <bdi>{{ districtName(d, locale) }}</bdi><span v-if="d.governorate !== form.governorate" class="text-muted"> · {{ governorates.nameOf(d.governorate) }}</span>
        </button>
      </p>
    </div>
  </div>
</template>
