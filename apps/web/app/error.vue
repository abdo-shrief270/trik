<script setup lang="ts">
import type { NuxtError } from '#app'

/**
 * The app itself stopped (C8, "the app failed to start"): a script that did not arrive, or a fault in a page. Opening
 * Trik again fixes both. Drawn outside the layouts and the kit's dialogs, with as little as possible that could fail too.
 * An address that does not exist has its own page (pages/[...slug].vue).
 */
defineProps<{ error: NuxtError }>()
const { t } = useI18n()
const open = () => window.location.assign('/')
</script>

<template>
  <main class="grid min-h-dvh place-items-center bg-surface-page px-5 py-8">
    <div class="w-full max-w-[460px] rounded-card border border-line bg-surface p-5 sm:p-7">
      <span class="grid size-12 place-items-center rounded-pill bg-warning-bg text-warning"><UiIcon name="alert" :size="22" /></span>
      <div role="alert">
        <h1 class="mt-4 font-display text-display font-bold tracking-[-0.02em]">{{ t('sessionUnavailable.crashTitle') }}</h1>
        <p class="mt-1.5 text-muted">{{ t('sessionUnavailable.crashBody') }}</p>
      </div>
      <UiButton size="lg" block class="mt-5" @click="open"><UiIcon name="refresh" :size="16" />{{ t('sessionUnavailable.reload') }}</UiButton>
    </div>
  </main>
</template>
