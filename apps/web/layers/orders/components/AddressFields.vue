<script setup lang="ts">
import type { AddressForm } from '../utils/orders'
import { applyParsed, districtName, districtOptions, matchDistrict, type AddressCheckLike, type DistrictLike } from '../utils/address'

/**
 * The delivery address fields: a box to paste what the customer wrote (Trik fills the fields from it,
 * POST /addresses/parse), then governorate → district, street and the rest. The district list is Trik's own data
 * (GET /addresses/districts); an area that is not in it can be typed, with "did you mean" from the fuzzy search.
 *
 *   <AddressFields v-model="address" :missing="missing" />
 *
 * `wide`: two columns from tablet width (a page of its own, not a card or a sheet).
 * `pair`: the governorate and the area side by side also in a narrow panel (the order form in a chat).
 * `missing`: the required fields to mark as empty (after a save attempt).
 */
const props = withDefaults(defineProps<{ missing?: readonly string[]; required?: boolean; wide?: boolean; pair?: boolean }>(), { missing: () => [], required: false, wide: false, pair: false })
const form = defineModel<AddressForm>({ required: true })
const { t, locale } = useI18n()
const governorates = useGovernorates()
const set = (patch: Partial<AddressForm>) => (form.value = { ...form.value, ...patch })
const field = (k: keyof AddressForm) => computed({ get: () => form.value[k], set: (v: string) => set({ [k]: v }) })
const street = field('street')
const building = field('building')
const floor = field('floor')
const apartment = field('apartment')
const landmark = field('landmark')
const raw = field('raw')
const requiredError = (k: string) => (props.missing.includes(k) ? t('create.err.required') : undefined)

// Paste → fields
const pasted = ref('')
const parsing = ref(false)
const parsed = ref<AddressCheckLike | null>(null)
const pasteNote = ref<{ tone: 'success' | 'warning' | 'danger'; text: string } | null>(null)
// Fills only the empty fields; when typed ones differ from the reading, "Replace all" offers to overwrite them.
const canReplace = ref(false)
async function parse(replace = false) {
  const text = pasted.value.trim()
  if (!text) return
  parsing.value = true
  pasteNote.value = null
  try {
    // "Replace all" reuses the reading: no second request.
    if (!replace || !parsed.value) {
      const res = await call(useApi().POST('/addresses/parse', { body: { text: text.slice(0, 500), governorate: form.value.governorate || null } }))
      parsed.value = res.data ?? null
    }
    const out = applyParsed(form.value, parsed.value, text, replace)
    form.value = out.form
    other.value = false
    canReplace.value = out.skipped.length > 0
    pasteNote.value = out.filled.length || out.skipped.length ? { tone: 'success', text: t(out.skipped.length ? 'orders.paste.filledEmpty' : 'orders.paste.filled') } : { tone: 'warning', text: t('orders.paste.nothing') }
  } catch (e) {
    parsed.value = null
    canReplace.value = false
    pasteNote.value = { tone: 'danger', text: t(e instanceof ApiError && e.status === 429 ? 'orders.paste.slowDown' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic') }
  } finally {
    parsing.value = false
  }
}

// Governorate → district
const { data: districts } = useAsyncData(
  () => `districts:${form.value.governorate}`,
  async () => {
    if (!form.value.governorate) return []
    try {
      return (await call(useApi().GET('/addresses/districts', { params: { query: { governorate: form.value.governorate } } }))).data ?? []
    } catch {
      return [] // the area can still be typed
    }
  },
  { watch: [() => form.value.governorate], default: () => [] as DistrictLike[] },
)
const governorate = computed({
  get: () => form.value.governorate,
  // A district belongs to its governorate: changing the governorate clears a district picked from the old list.
  set: (v: string) => set({ governorate: v, ...(v !== form.value.governorate && matchDistrict(form.value.area, districts.value) ? { area: '' } : {}) }),
})
const OTHER = '__other'
const other = ref(false)
const known = computed(() => matchDistrict(form.value.area, districts.value))
const typing = computed(() => !districts.value.length || other.value || (!!form.value.area.trim() && !known.value))
const district = computed({
  get: () => (typing.value ? OTHER : known.value?.name_ar ?? ''),
  set: (v: string) => {
    other.value = v === OTHER
    if (v !== OTHER) set({ area: v })
  },
})
const area = field('area')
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
</script>

<template>
  <div class="space-y-3">
    <div class="rounded-control bg-surface-sunken p-3">
      <UiTextarea v-model="pasted" dir="auto" :rows="2" :maxlength="500" :label="t('orders.paste.label')" :hint="t('orders.paste.hint')" />
      <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2">
        <UiButton size="sm" variant="secondary" :loading="parsing" :disabled="!pasted.trim()" @click="parse()">{{ t('orders.paste.button') }}</UiButton>
        <UiButton v-if="canReplace" size="sm" variant="ghost" :disabled="parsing" @click="parse(true)">{{ t('orders.paste.replaceAll') }}</UiButton>
        <AddressConfidence v-if="parsed" :address="{ check: parsed }" />
      </div>
      <p v-if="pasteNote" role="status" class="mt-2 text-caption" :class="TONE_TEXT[pasteNote.tone]">{{ pasteNote.text }}</p>
    </div>

    <div class="grid gap-3" :class="[wide ? 'md:grid-cols-2' : '', pair ? 'grid-cols-2' : '']">
      <UiSelect v-model="governorate" :required="required" :label="t('board.governorate')" :options="[{ value: '', label: t('orders.chooseGovernorate') }, ...governorates.options.value]" :error="requiredError('governorate')" />
      <UiSelect
        v-if="districts.length"
        v-model="district"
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
    <div class="grid gap-3" :class="wide ? 'md:grid-cols-2' : ''">
      <UiInput v-model="street" dir="auto" :required="required" :label="t('orders.street')" :error="requiredError('street')" />
      <div class="grid grid-cols-3 gap-3">
        <UiInput v-model="building" dir="auto" :label="t('order.building')" />
        <UiInput v-model="floor" dir="auto" :label="t('order.floor')" />
        <UiInput v-model="apartment" dir="auto" :label="t('orders.apartment')" />
      </div>
      <UiInput v-model="landmark" dir="auto" :label="t('orders.landmark')" />
      <UiInput v-if="!pair || raw" v-model="raw" dir="auto" :label="t('orders.raw')" :hint="t('orders.rawHint')" />
    </div>
  </div>
</template>
