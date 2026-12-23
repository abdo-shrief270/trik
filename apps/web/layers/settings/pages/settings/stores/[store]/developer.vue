<script setup lang="ts">
/** A store's developer tools (#121): its API keys and signed webhooks, below Stores. */
const { t, locale } = useI18n()
const { can } = usePermissions()
const { store, status, error, refresh } = useStore()
useHead({ title: () => `${t('stores.dev.title')} · ${t('brand.name')}` })
</script>

<template>
  <SettingsFrame :title="t('stores.dev.title')" :subtitle="store?.name ?? undefined" back="/settings/stores" :back-label="t('settingsNav.stores')" feature="commerce" permission="commerce.stores.view">
    <UiErrorState v-if="error" :message="t('errors.generic')" @retry="refresh()" />
    <UiSkeletonRows v-else-if="status === 'pending' && !store" shape="cards" :rows="2" />
    <UiProblemState v-else-if="!store" kind="not-found"><UiButton to="/settings/stores" variant="secondary" size="sm">{{ t('settingsNav.stores') }}</UiButton></UiProblemState>
    <StoreDeveloperPanel v-else :store="store" :can-manage="can('commerce.stores.manage')" />
    <template #aside><SettingsNotes :title="t('settingsUi.goodToKnow')" :items="[t('stores.dev.secretOnce'), t('stores.dev.webhooksHint')]" :href="helpUrl('custom-store-api', locale)" /></template>
  </SettingsFrame>
</template>
