<script setup lang="ts">
/** Asks for a fresh authenticator code when a sensitive action needs a step-up (ADR 0013 §3) and its own dialog did not. */
const { t } = useI18n()
const { pending, answer } = useStepUp()
const code = ref('')
const open = computed({ get: () => !!pending.value, set: (v) => { if (!v) answer(null) } })
watch(pending, () => (code.value = ''))
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('stepUp.title')">
    <form id="step-up" class="flex flex-col gap-4" novalidate @submit.prevent="code.length === 6 && answer(code)">
      <p class="text-muted">{{ t('stepUp.body') }}</p>
      <HqOtp v-if="open" v-model="code" :label="t('signIn.code')" autofocus />
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="answer(null)">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="step-up" :disabled="code.length !== 6">{{ t('stepUp.confirm') }}</UiButton>
    </template>
  </UiModal>
</template>
