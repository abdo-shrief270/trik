<script setup lang="ts">
/** Help as a page (A11 on a phone, opened from More): the guides, the system status, the shortcuts and Trik support. */
const { t } = useI18n()
useHead({ title: () => `${t('shell.help.title')} · ${t('brand.name')}` })
</script>

<template>
  <UiFrame :title="t('shell.help.title')">
    <div class="w-full max-w-2xl"><HelpMenu variant="rows" /></div>
  </UiFrame>
</template>
