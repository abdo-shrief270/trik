<script setup lang="ts">
/** "Faster answers": the guides for what sellers ask most. */
const { t, locale } = useI18n()
</script>

<template>
  <UiEndPanelSection :title="t('support.faster.title')">
    <ul class="flex flex-col gap-1.5">
      <li v-for="a in FASTER_ANSWERS" :key="a.id">
        <a :href="helpUrl(a.topic, locale)" target="_blank" rel="noopener" class="flex items-center gap-2 text-indigo hover:underline max-md:min-h-11"><span class="min-w-0 flex-1">{{ t(`support.faster.${a.id}`) }}</span><UiIcon name="chevronRight" :size="14" class="text-muted md:hidden" /><span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </li>
    </ul>
  </UiEndPanelSection>
</template>
