<script setup lang="ts">
/** "Still stuck?": support is reached from inside the app (docs/guides: get-support), so this leads there. */
defineProps<{ hideGuide?: boolean; stacked?: boolean }>()
const { t } = useI18n()
const { guideLink, supportUrl } = useHelp()
</script>

<template>
  <aside class="flex flex-wrap items-center justify-between gap-x-10 gap-y-4 rounded-card border border-indigo-soft bg-surface-selected p-5 lg:p-6" :class="stacked ? 'flex-col !items-start' : ''" :aria-label="t('help.support.title')">
    <div class="min-w-0 flex-[1_1_320px]">
      <h2 class="font-display text-[21px] font-bold">{{ t('help.support.title') }}</h2>
      <p class="mt-1 max-w-[34em] text-[16px] text-soft">{{ t('help.support.body') }}</p>
    </div>
    <div class="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
      <UiButton :to="supportUrl" external>{{ t('help.support.contact') }}</UiButton>
      <UiButton v-if="!hideGuide" :to="guideLink(HELP_SUPPORT_GUIDE)" variant="ghost">{{ t('help.support.how') }}</UiButton>
    </div>
  </aside>
</template>
