<script setup lang="ts">
// lang and dir follow the chosen language (Arabic: rtl), as in the seller app. Without this, HQ in Arabic rendered
// left to right: nothing set the document's direction.
const { locale, locales } = useI18n()
const current = computed(() => locales.value.find((l) => l.code === locale.value))
useHead({
  htmlAttrs: {
    lang: computed(() => current.value?.language ?? locale.value),
    dir: computed(() => current.value?.dir ?? 'ltr'),
  },
})
</script>

<template>
  <NuxtLayout>
    <NuxtPage />
  </NuxtLayout>
  <UiToaster />
  <!-- answers useConfirm() anywhere in the app -->
  <UiConfirmDialog />
</template>
