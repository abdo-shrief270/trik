<script setup lang="ts">
/**
 * Over a form with amounts: the shop's currency could not be read, so its amount fields wait (`currencyKnown` of
 * `useWorkspaceSettings()` disables them) and here is why, with a way to try again. An amount typed with another currency's
 * decimals would be ten times off (KWD has three). Nothing to see while the currency is known or still on its way.
 *
 *   <CurrencyNotice />
 *   <UiInput v-model="price" :disabled="!currencyKnown" … />
 */
const { t } = useI18n()
const { currencyKnown, currencyFailed, refresh } = useWorkspaceSettings()
const trying = ref(false)
async function again() {
  if (trying.value) return
  trying.value = true
  try { await refresh() } finally { trying.value = false }
}
</script>

<template>
  <UiAlert v-if="!currencyKnown && (currencyFailed || trying)" tone="warning" data-currency-unread>
    {{ t('errors.currency-unread') }}
    <template #action><UiButton size="sm" variant="secondary" :loading="trying" @click="again">{{ t('ui.error.retry') }}</UiButton></template>
  </UiAlert>
</template>
