<script setup lang="ts">
/** The two pages of one automation: its steps, and its runs and versions. */
defineProps<{ id: string; current: 'steps' | 'runs' }>()
const { t } = useI18n()
</script>

<template>
  <div><UiTabs :label="t('automations.tabs.label')" :model-value="current" :tabs="[{ id: 'steps', label: t('automations.tabs.steps'), to: `/automations/${id}` }, { id: 'runs', label: t('automations.tabs.runs'), to: `/automations/${id}/runs` }]" /></div>
</template>
