<script setup lang="ts">
/** The help desk (H8). On a computer the queue sits beside the ticket; here nothing is open yet. On a phone this is the queue. */
const { t } = useI18n()
const wide = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('nav.desk')} · Trik HQ` })
</script>

<template>
  <UiFrame flush :title="t('nav.desk')">
    <template #topbar><HqSub>{{ t('desk.sub') }}</HqSub></template>
    <div class="flex min-h-0 flex-1">
      <div class="flex min-h-0 min-w-0 flex-1 flex-col border-line md:max-w-sm md:border-e"><DeskQueue /></div>
      <div v-if="wide" class="min-w-0 flex-1"><UiEmptyState icon="chat" centered class="h-full" :title="t('desk.pickTitle')" :body="t('desk.pickBody')" /></div>
    </div>
  </UiFrame>
</template>
