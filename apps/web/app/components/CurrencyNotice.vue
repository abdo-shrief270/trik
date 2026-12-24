<script setup lang="ts">
/**
 * Over a form with amounts: the shop's currency could not be read, so its amount fields wait (`currencyKnown` of
 * `useWorkspaceSettings()` disables them) and here is why, with a way to try again. An amount typed with another currency's
 * decimals would be ten times off (KWD has three). Nothing to see while the currency is known, or on its way for less than
 * five seconds: past that an answer that hangs is asked for again, so nobody waits beside a dead field without a word.
 *
 *   <CurrencyNotice />
 *   <UiInput v-model="price" :disabled="!currencyKnown" … />
 */
const { t } = useI18n()
const { currencyKnown, currencyFailed, refresh } = useWorkspaceSettings()
const trying = ref(false)
const slow = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
function wait() {
  clearTimeout(timer)
  slow.value = false
  timer = setTimeout(() => { trying.value = false; slow.value = true }, 5000)
}
watch(() => !currencyKnown.value && !currencyFailed.value, (waiting) => { if (waiting) wait(); else clearTimeout(timer) }, { immediate: true })
onScopeDispose(() => clearTimeout(timer))
async function again() {
  if (trying.value) return
  trying.value = true
  wait()
  // a new request, also beside one that never answers (the shared one would be waited for again)
  try { await refresh({ dedupe: 'cancel' }) } finally { trying.value = false }
}
</script>

<template>
  <UiAlert v-if="!currencyKnown && (currencyFailed || trying || slow)" tone="warning" data-currency-unread>
    {{ t('errors.currency-unread') }}
    <template #action><UiButton size="sm" variant="secondary" :loading="trying" @click="again">{{ t('ui.error.retry') }}</UiButton></template>
  </UiAlert>
</template>
