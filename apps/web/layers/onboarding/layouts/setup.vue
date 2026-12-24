<script setup lang="ts">
/**
 * The setup pages (W50 to W52): no menus, so a new shop has one thing in front of it. The page draws its own header with
 * the progress and the way out ("Skip for now"). Notices (offline, suspended, maintenance) still show.
 */
const { t } = useI18n()
useShopClock()
</script>

<template>
  <div class="relative flex min-h-dvh flex-col bg-surface md:bg-surface-page">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-indigo focus:px-4 focus:py-2 focus:text-white">{{ t('shell.skip') }}</a>
    <AppBanners />
    <main id="main" tabindex="-1" class="flex flex-1 flex-col outline-none"><slot /></main>
    <UiToaster />
  </div>
</template>
