<script setup lang="ts">
import { t } from '../i18n'
</script>

<template>
  <s-page heading="Trik">
    <s-section :accessibilityLabel="t('loading')"><s-stack alignItems="center" padding="large"><s-spinner size="large" :accessibilityLabel="t('loading')" /></s-stack></s-section>
  </s-page>
</template>
