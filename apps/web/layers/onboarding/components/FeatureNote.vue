<script setup lang="ts">
/**
 * The quiet line at the bottom of a page whose feature is in Beta or Pilot (M9), and until when it is on when Trik set
 * an end date. Draws nothing otherwise:
 *
 *   <FeatureNote feature="automations" />
 */
const props = defineProps<{ feature: string }>()
const { t, locale } = useI18n()
const { detail } = useFeatures()
const badge = computed(() => detail(props.feature)?.badge ?? null)
const until = computed(() => detail(props.feature)?.until ?? null)
</script>

<template>
  <p v-if="badge || until" class="text-caption text-muted">
    <template v-if="badge">{{ t('featurePage.badge.note') }} <NuxtLink to="/support" class="text-indigo hover:underline">{{ t('featurePage.badge.tell') }}</NuxtLink></template>
    <template v-if="until"> {{ t('featurePage.badge.until', { date: formatDate(until, locale, 'long') }) }}</template>
  </p>
</template>
