<script setup lang="ts">
/** One card (or a short text) on a quiet page, outside the app shell: unsubscribing, a page that does not exist while signed out. */
</script>

<template>
  <div class="flex min-h-dvh flex-col bg-surface-page px-5 py-6 sm:px-10 sm:py-7">
    <SiteHeader />
    <main id="main" class="mx-auto flex w-full max-w-[460px] flex-1 flex-col justify-center py-8">
      <slot />
    </main>
    <SiteFooter short />
    <UiToaster />
  </div>
</template>
