<script setup lang="ts">
/**
 * The layout of the onboarding flow (W50 to W52): the page alone, without the rail, the tabs or the command bar,
 * as the drawings have it. Trik's notices (a suspended workspace, an unconfirmed email, being offline) still show
 * above the page, and toasts still appear. The document scrolls; the page brings its own header.
 */
const { t } = useI18n()
const route = useRoute()
const main = ref<HTMLElement | null>(null)
usePageMotion(main, () => route.path)
watch(() => route.path, async () => {
  await nextTick()
  window.scrollTo(0, 0)
  main.value?.focus({ preventScroll: true })
})
</script>

<template>
  <div class="relative flex min-h-dvh flex-col bg-surface-page">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-indigo focus:px-4 focus:py-2 focus:text-white">{{ t('shell.skip') }}</a>
    <AppBanners />
    <main id="main" ref="main" tabindex="-1" class="flex min-w-0 flex-1 flex-col outline-none"><slot /></main>
    <UiToaster />
  </div>
</template>
