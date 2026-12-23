<script setup lang="ts">
/** Why a number cannot be connected right now: the account's email is not confirmed, or the plan's numbers are used up. */
defineProps<{ email: boolean; plan: boolean }>()
const { t } = useI18n()
</script>

<template>
  <UiAlert v-if="email" tone="warning" :title="t('whatsapp.onboard.email.title')">
    {{ t('whatsapp.onboard.email.body') }}
    <template #action><UiButton to="/settings/profile" variant="secondary" size="sm">{{ t('whatsapp.onboard.email.action') }}</UiButton></template>
  </UiAlert>
  <UiAlert v-else tone="warning">
    {{ t(plan ? 'whatsapp.list.limitFullPlan' : 'whatsapp.list.limitFull') }}
    <template #action><UiButton :to="plan ? '/settings/billing' : '/support'" variant="secondary" size="sm">{{ t(plan ? 'whatsapp.onboard.actions.billing' : 'whatsapp.onboard.actions.support') }}</UiButton></template>
  </UiAlert>
</template>
