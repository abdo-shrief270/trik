<script setup lang="ts">
/**
 * The price of an add-on offer (#193), typed in the shop's currency and kept in minor units. Arabic digits work; what is
 * not an amount in that currency (letters, or more decimals than it has) is refused and said, never rounded: the model is
 * NaN then, and the page does not save it.
 */
defineProps<{ hideLabel?: boolean; error?: string; disabled?: boolean }>()
const model = defineModel<number>({ required: true })
const { t, locale } = useI18n()
const { currency, currencyKnown } = useWorkspaceSettings()
const MAX = 10_000_000 // the API's own limit for an offer
const typed = ref('')
const left = ref(false)
const read = (v: string) => parseMinorUnits(v, MAX, currency.value) ?? Number.NaN
watch([model, currency, currencyKnown], ([v]) => {
  if (!currencyKnown.value) return void (typed.value = '')
  if (!Object.is(read(typed.value), v)) typed.value = minorUnitsToInput(v, currency.value)
}, { immediate: true })
function type(v: string) {
  typed.value = v
  left.value = false
  model.value = read(v)
}
const problem = computed(() => (left.value && Number.isNaN(model.value) ? t('rulesPage.offerPrice', { n: currencyDigits(currency.value), max: formatMoney({ amount: MAX, currency: currency.value }, locale.value) }) : undefined))
</script>

<template>
  <UiInput
    :model-value="typed" inputmode="decimal" dir="ltr" maxlength="14" autocomplete="off" :label="t('powerups.settings.upsell.price', { currency: currencyLabel(currency, locale) })" :hide-label="hideLabel"
    :error="problem ?? error" :disabled="disabled || !currencyKnown" @update:model-value="type" @focusout="left = true"
  />
</template>
