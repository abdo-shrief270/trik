<script setup lang="ts">
import type { AddressForm } from '../utils/orders'
import { applyParsed, type AddressCheckLike } from '../utils/address'

/**
 * The delivery address fields: a box to paste what the customer wrote (Trik fills the fields from it,
 * POST /addresses/parse), then governorate → district (`AddressPlace`), street and the rest.
 *
 *   <AddressFields v-model="address" :missing="missing" />
 *
 * `wide`: two columns from tablet width (a page of its own, not a card or a sheet).
 * `pair`: the governorate and the area side by side also in a narrow panel (the order form in a chat).
 * `missing`: the required fields to mark as empty (after a save attempt).
 */
const props = withDefaults(defineProps<{ missing?: readonly string[]; required?: boolean; wide?: boolean; pair?: boolean }>(), { missing: () => [], required: false, wide: false, pair: false })
const form = defineModel<AddressForm>({ required: true })
const { t } = useI18n()
const set = (patch: Partial<AddressForm>) => (form.value = { ...form.value, ...patch })
const field = (k: keyof AddressForm) => computed({ get: () => form.value[k], set: (v: string) => set({ [k]: v }) })
const street = field('street')
const building = field('building')
const floor = field('floor')
const apartment = field('apartment')
const landmark = field('landmark')
const raw = field('raw')
const requiredError = (k: string) => (props.missing.includes(k) ? t('create.err.required') : undefined)

const placeLists = ref<{ reset: () => void } | null>(null)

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
    placeLists.value?.reset()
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

    <AddressPlace ref="placeLists" v-model="form" :missing="missing" :required="required" :wide="wide" :pair="pair" />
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
