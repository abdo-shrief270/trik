<script setup lang="ts">
/**
 * Settings › WhatsApp. Where Trik has turned on "Connect WhatsApp" for the workspace (the `whatsapp_onboarding`
 * feature) this is the guided setup (S8, S9): numbers and their health, the test number, templates and the ready ones.
 * Everywhere else it is the screen as it was (connect with the provider's details, templates per number).
 */
const { t } = useI18n()
const { optIn, pending } = useFeatures()
useHead({ title: () => `${t('whatsapp.title')} · ${t('brand.name')}` })
</script>

<template>
  <WaSetup v-if="optIn('whatsapp_onboarding')" />
  <SettingsFrame v-else :subtitle="t('settingsUi.whatsapp.sub')" permission="whatsapp.numbers.view">
    <div v-if="pending" class="flex flex-col gap-4"><UiSkeleton v-for="n in 2" :key="n" class="h-40 w-full !rounded-card" /></div>
    <WaLegacySettings v-else />
  </SettingsFrame>
</template>
