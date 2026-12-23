<script setup lang="ts">
// lang and dir follow the chosen language (Arabic: rtl), as in the seller app. Without this, HQ in Arabic rendered
// left to right: nothing set the document's direction.
const { t, locale, locales } = useI18n()
const current = computed(() => locales.value.find((l) => l.code === locale.value))
useHead({
  htmlAttrs: {
    lang: computed(() => current.value?.language ?? locale.value),
    dir: computed(() => current.value?.dir ?? 'ltr'),
  },
})

// the session could not be read (see useAdminSession): nothing of HQ can be drawn, and nobody was signed out
const route = useRoute()
const { staff, unavailable, token, load } = useAdminSession()
const waiting = computed(() => (unavailable.value && !staff.value && route.path !== '/sign-in' ? unavailable.value : null))
const retrying = ref(false)
async function retry() {
  retrying.value = true
  await load()
  retrying.value = false
  if (!token.value) await navigateTo('/sign-in')
}
</script>

<template>
  <main v-if="waiting" class="grid min-h-dvh place-items-center bg-surface-page p-4">
    <UiErrorState centered :title="t('ui.problem.unavailable.title')" :message="t(waiting.status === 0 ? 'errors.network' : 'ui.problem.unavailable.body')" :retrying="retrying" @retry="retry" />
  </main>
  <NuxtLayout v-else>
    <NuxtPage />
  </NuxtLayout>
  <UiToaster />
  <!-- answers useConfirm() anywhere in the app -->
  <UiConfirmDialog />
</template>
