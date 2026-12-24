<script setup lang="ts">
import { t } from '../i18n'

defineProps<{ app: string }>()
</script>

<template>
  <s-page heading="Trik">
    <s-button slot="primary-action" variant="primary" :href="app" target="_blank">{{ t('openTrik') }}</s-button>
    <s-section :heading="t('offTitle')"><s-paragraph>{{ t('offText') }}</s-paragraph></s-section>
  </s-page>
</template>
