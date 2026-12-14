<script setup lang="ts">
/** "Still stuck?": support is reached from inside the app (docs/guides: get-support), so this leads there. */
defineProps<{ hideGuide?: boolean }>()
const { t } = useI18n()
const { guideLink, supportUrl } = useHelp()
</script>

<template>
  <aside class="rounded-3xl bg-indigo-soft p-8" :aria-label="t('help.support.title')">
    <h2 class="font-display text-2xl font-bold">{{ t('help.support.title') }}</h2>
    <p class="mt-2 max-w-xl text-lg text-muted">{{ t('help.support.body') }}</p>
    <div class="mt-6 flex flex-wrap gap-3">
      <UiButton :to="supportUrl" external>{{ t('help.support.contact') }}</UiButton>
      <UiButton v-if="!hideGuide" :to="guideLink(HELP_SUPPORT_GUIDE)" variant="ghost">{{ t('help.support.how') }}</UiButton>
    </div>
  </aside>
</template>
