<script setup lang="ts">
/**
 * Settings › WhatsApp. Where Trik has turned on "Connect WhatsApp" for the workspace (the `whatsapp_onboarding`
 * feature) this is the guided setup: numbers and their health, the test number, templates and the library.
 * Everywhere else it is the screen as it was (connect with the provider's details, templates per number).
 */
const { t } = useI18n()
const { optIn, pending } = useFeatures()
useHead({ title: () => `${t('whatsapp.title')} · ${t('brand.name')}` })
</script>

<template>
  <SettingsFrame>
    <WaSetup v-if="optIn('whatsapp_onboarding')" />
    <div v-else-if="pending" class="space-y-4"><UiSkeleton v-for="n in 2" :key="n" class="h-40 w-full !rounded-card" /></div>
    <WaLegacySettings v-else />
  </SettingsFrame>
</template>
