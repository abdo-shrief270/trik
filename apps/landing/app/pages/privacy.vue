<script setup lang="ts">
// Change the date and version whenever the text in i18n/locales (legal.privacy) changes.
const updated = '2026-12-26'
usePageSeo('privacy', { updated })
</script>

<template>
  <LegalDocument doc="privacy" :updated="updated" version="1.2" />
</template>
