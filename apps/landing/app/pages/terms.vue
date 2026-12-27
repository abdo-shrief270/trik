<script setup lang="ts">
// Change the date and version whenever the text in i18n/locales (legal.terms) changes.
const updated = '2026-11-30'
usePageSeo('terms', { updated })
</script>

<template>
  <LegalDocument doc="terms" :updated="updated" version="1.1" />
</template>
