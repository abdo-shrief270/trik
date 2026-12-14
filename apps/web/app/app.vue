<script setup lang="ts">
// lang and dir follow the chosen language (Arabic: rtl). Set directly from the locale: in a client-only app
// useLocaleHead leaves them empty on the first load, so Arabic pages rendered without RTL until a switch.
const { locale, locales } = useI18n()
const current = computed(() => locales.value.find((l) => l.code === locale.value))
useHead({
  htmlAttrs: {
    lang: computed(() => current.value?.language ?? locale.value),
    dir: computed(() => current.value?.dir ?? 'rtl'),
  },
})

// /auth/me failed with something other than 401: show that, not a page that needs (or redirects) a user.
const session = useSessionStore()
const route = useRoute()
const unavailable = computed(() => (session.unavailable && !session.user && route.meta.auth !== 'public' ? session.unavailable : null))
</script>

<template>
  <SessionUnavailable v-if="unavailable" :problem="unavailable" />
  <NuxtLayout v-else>
    <NuxtPage />
  </NuxtLayout>
  <!-- answers useConfirm() anywhere in the app -->
  <UiConfirmDialog />
</template>
