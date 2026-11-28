<script setup lang="ts">
/** Asks for a fresh authenticator code when a sensitive action needs a step-up (ADR 0013 §3). */
const { t } = useI18n()
const { pending, answer } = useStepUp()
const code = ref('')
const open = computed({ get: () => !!pending.value, set: (v) => { if (!v) cancel() } })
watch(pending, () => (code.value = ''))

function submit() {
  if (code.value.trim()) answer(code.value.replace(/\s+/g, ''))
}
function cancel() {
  answer(null)
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('stepUp.title')">
    <form id="step-up" class="space-y-4" novalidate @submit.prevent="submit">
      <p class="text-[15px] text-muted">{{ t('stepUp.body') }}</p>
      <UiInput v-model="code" :label="t('signIn.code')" inputmode="numeric" autocomplete="one-time-code" dir="ltr" />
    </form>
    <template #footer>
      <UiButton variant="ghost" @click="cancel">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="step-up">{{ t('stepUp.confirm') }}</UiButton>
    </template>
  </UiModal>
</template>
