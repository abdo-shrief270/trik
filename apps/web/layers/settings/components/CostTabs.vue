<script setup lang="ts">
/** The two pages of Settings › Costs: WhatsApp messages (S21) and Products and profit (S22), each where it is on. */
const { t } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
const tabs = computed(() => [
  ...(enabled('reports') && can('analytics.reports.view') ? [{ id: 'messages', label: t('costsPage.tabs.messages'), to: '/settings/message-costs' }] : []),
  ...(enabled('profit') && can('profit.finance.read') ? [{ id: 'products', label: t('costsPage.tabs.products'), to: '/settings/message-costs/products' }] : []),
])
</script>

<template><UiTabs v-if="tabs.length > 1" :label="t('costsPage.title')" :tabs="tabs" /></template>
