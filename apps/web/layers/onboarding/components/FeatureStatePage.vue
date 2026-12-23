<script setup lang="ts">
import type { FeatureView } from '../../../app/utils/features'
import { featurePageKind } from '../utils/featurePages'

/**
 * What a page shows when its feature is not on for this seller (M9). The layout puts it in place of the feature's
 * own page; nothing here is an error and nothing is red:
 *
 * - locked: the rich page (W60), with the plan and the way to it;
 * - coming soon: what is announced, and the date when the API gives one;
 * - hidden: "this page is not part of your workspace" (an old link or a bookmark);
 * - turned off while the page was open: what was kept, until the next page change.
 */
const props = defineProps<{ feature: string; view: FeatureView; turnedOff?: boolean }>()
const { t, locale } = useI18n()
const { detail } = useFeatures()
const { name } = useFeaturePage(() => props.feature)
const { busy, told, tellMe } = useFeatureRequests(() => props.feature)
const kind = computed(() => featurePageKind(props.view, !!props.turnedOff))
const expected = computed(() => detail(props.feature)?.expected ?? null)
</script>

<template>
  <FeatureLockedPage v-if="kind === 'locked'" :feature="feature" />
  <UiFrame v-else :title="kind === 'hidden' ? t('featurePage.hidden.title') : name">
    <template v-if="kind === 'soon'" #topbar><UiFeatureMark state="soon" long /></template>
    <div class="max-w-3xl px-gutter py-4">
      <UiAlert v-if="kind === 'turned-off'" tone="warning" :title="t('featurePage.turnedOff.title', { name })" live="polite">
        {{ t('featurePage.turnedOff.body') }}
        <template #action>
          <UiButton to="/" variant="secondary" size="sm">{{ t('featurePage.turnedOff.home') }}</UiButton>
          <UiButton to="/support" variant="ghost" size="sm">{{ t('featurePage.turnedOff.why') }}</UiButton>
        </template>
      </UiAlert>
      <section v-else-if="kind === 'soon'" class="rounded-card border border-line bg-surface p-5">
        <div role="status"><h2 class="text-title font-semibold">{{ t('featurePage.soon.headline', { name }) }}</h2></div>
        <p class="mt-1 text-muted">{{ expected ? t('featurePage.soon.expected', { date: formatDate(expected, locale, 'long') }) : t('featurePage.soon.noDate') }}</p>
        <p class="mt-1 text-caption text-muted">{{ t('featurePage.soon.body') }}</p>
        <div class="mt-3 flex flex-wrap items-center gap-2">
          <p v-if="told" class="flex items-center gap-2 font-medium text-success" role="status"><UiIcon name="check" :size="16" />{{ t('featurePage.requests.told') }}</p>
          <UiButton v-else size="sm" variant="secondary" :loading="busy" data-tell-me @click="tellMe"><UiIcon name="bell" :size="14" />{{ t('featurePage.requests.tell') }}</UiButton>
          <UiButton to="/" variant="ghost" size="sm">{{ t('featurePage.hidden.home') }}</UiButton>
        </div>
      </section>
      <section v-else class="rounded-card border border-line bg-surface p-5">
        <div role="status"><h2 class="text-title font-semibold">{{ t('featurePage.hidden.headline') }}</h2></div>
        <p class="mt-1 text-muted">{{ t('featurePage.hidden.body') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <UiButton to="/" variant="secondary" size="sm">{{ t('featurePage.hidden.home') }}</UiButton>
          <UiButton to="/support" variant="ghost" size="sm">{{ t('ui.error.support') }}</UiButton>
        </div>
      </section>
    </div>
  </UiFrame>
</template>
