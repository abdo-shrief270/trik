<script setup lang="ts">
import { CAMPAIGN_SAMPLE, LOCKED_SIDE } from '../utils/featurePages'

/**
 * A page whose feature is in a bigger plan (W60): what the feature does, a sample where one is drawn, the plan that
 * includes it and the way to it. Every locked page of the app is this one; the layout puts it in place of the
 * feature's own page (`featureForPath`), so it is never an error and never a dead end.
 *
 *   <FeatureLockedPage feature="campaigns" />
 *
 * Campaigns and Automations have their own words (`featurePage.stories.*`); any other feature gets the general ones.
 */
const props = defineProps<{ feature: string }>()
const { t, locale } = useI18n()
const { info, name, planName, canUpgrade } = useFeaturePage(() => props.feature)
const desk = useMediaQuery(FRAME_QUERY.desk)

const story = computed(() => info.value.story)
const base = computed(() => `featurePage.stories.${story.value}`)
const side = computed(() => (story.value === 'general' ? null : LOCKED_SIDE[story.value]))
const headline = computed(() => {
  if (story.value !== 'general') return t(`${base.value}.headline`)
  return planName.value ? t(`${base.value}.headlinePlan`, { name: name.value, plan: planName.value }) : t(`${base.value}.headline`, { name: name.value })
})
const n = (v: number | null) => (v === null ? '–' : formatNumber(v, locale.value))
const pct = (v: number | null) => (v === null ? '–' : formatPercent(v, locale.value, 0))
</script>

<template>
  <UiFrame :title="name" :side-label="t('featurePage.locked.sideLabel')">
    <template v-if="side" #side>
      <UiButton block variant="secondary" disabled><UiIcon name="lock" :size="14" />{{ t(`${base}.action`) }}</UiButton>
      <p class="mt-4 px-2 text-caption font-semibold text-muted">{{ t(`${base}.side.${side.title}`) }}</p>
      <ul class="mt-1">
        <li v-for="item in side.items" :key="item" class="px-2 py-1.5 text-muted">{{ t(`${base}.side.${item}`) }}</li>
      </ul>
      <p class="mt-4 px-2 text-caption text-muted">{{ t(`${base}.sideNote`) }}</p>
    </template>
    <template #topbar>
      <span class="ms-auto"><UiFeatureMark state="locked" long :plan="planName ?? undefined" /></span>
    </template>

    <div class="flex max-w-4xl flex-col gap-4 px-gutter py-4">
      <section class="rounded-card border border-line bg-surface p-5">
        <h2 class="font-display text-h1 font-bold">{{ headline }}</h2>
        <p class="mt-2 max-w-2xl text-soft">{{ t(`${base}.lead`) }}</p>
        <ul v-if="story !== 'general'" class="mt-5 flex flex-col gap-4">
          <li v-for="i in ['1', '2', '3']" :key="i" class="flex items-start gap-3">
            <UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" />
            <div class="min-w-0">
              <p class="font-medium">{{ t(`${base}.points.${i}.title`) }}</p>
              <p class="mt-0.5 text-caption text-muted">{{ t(`${base}.points.${i}.body`) }}</p>
            </div>
          </li>
        </ul>
      </section>

      <!-- the drawing's sample shop, under the word Sample: never the seller's numbers -->
      <section v-if="story === 'campaigns'" class="overflow-hidden rounded-card border border-line bg-surface">
        <header class="flex flex-wrap items-center gap-x-2.5 gap-y-1 px-4 py-3">
          <h2 class="text-title font-semibold">{{ t('featurePage.locked.sample.title') }}</h2>
          <p class="text-caption text-muted max-md:hidden">{{ t('featurePage.locked.sample.note') }}</p>
          <UiChip class="ms-auto" tone="out">{{ t('featurePage.locked.sample.chip') }}</UiChip>
        </header>
        <div class="max-md:hidden">
          <table class="w-full text-start">
            <caption class="sr-only">{{ t(`${base}.sample.caption`) }}</caption>
            <thead class="border-y border-line bg-surface-page text-caption text-muted">
              <tr>
                <th scope="col" class="px-4 py-2.5 text-start font-medium">{{ t(`${base}.sample.campaign`) }}</th>
                <th scope="col" class="px-3 py-2.5 text-end font-medium">{{ t(`${base}.sample.audience`) }}</th>
                <th scope="col" class="px-3 py-2.5 text-start font-medium">{{ t(`${base}.sample.status`) }}</th>
                <th v-for="c in ['delivered', 'read', 'replies', 'orders']" :key="c" scope="col" class="px-3 py-2.5 text-end font-medium">{{ t(`${base}.sample.${c}`) }}</th>
                <th scope="col" class="px-4 py-2.5 text-end font-medium">{{ t(`${base}.sample.revenue`) }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in CAMPAIGN_SAMPLE" :key="row.key" class="border-b border-line-soft last:border-b-0">
                <th scope="row" class="px-4 py-3 text-start font-normal">
                  <span class="block font-medium">{{ t(`${base}.sample.${row.key}`) }}</span>
                  <span class="block text-caption text-muted">{{ t(`${base}.sample.${row.key}Sub`) }}</span>
                </th>
                <td class="px-3 py-3 text-end">{{ n(row.audience) }}</td>
                <td class="px-3 py-3"><UiChip :tone="row.tone">{{ t(`${base}.sample.${row.key}Status`) }}</UiChip></td>
                <td class="px-3 py-3 text-end">{{ n(row.delivered) }}</td>
                <td class="px-3 py-3 text-end">{{ pct(row.read) }}</td>
                <td class="px-3 py-3 text-end">{{ n(row.replies) }}</td>
                <td class="px-3 py-3 text-end">{{ n(row.orders) }}</td>
                <td class="px-4 py-3 text-end font-semibold">{{ n(row.revenue) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <ul class="px-4 md:hidden">
          <li v-for="row in CAMPAIGN_SAMPLE.filter((r) => r.delivered !== null)" :key="row.key" class="border-t border-line-soft py-3">
            <div class="flex items-start justify-between gap-3">
              <p class="min-w-0 font-medium">{{ t(`${base}.sample.${row.key}`) }}</p>
              <UiChip :tone="row.tone">{{ t(`${base}.sample.${row.key}Status`) }}</UiChip>
            </div>
            <p class="text-caption text-muted">{{ t(`${base}.sample.${row.key}Sub`) }}</p>
            <p class="mt-1 text-caption text-soft">{{ t(`${base}.sample.line`, { delivered: n(row.delivered), orders: n(row.orders), revenue: n(row.revenue) }) }}</p>
          </li>
          <li class="border-t border-line-soft py-3 text-caption text-muted">{{ t('featurePage.locked.sample.foot') }}</li>
        </ul>
      </section>

      <!-- below 1200 px the plan is part of the page (the phone drawing), not a folded panel -->
      <FeaturePlanCard v-if="!desk" :feature="feature" />
    </div>

    <UiBottomBar v-if="canUpgrade" phone-only :label="t('featurePage.locked.upgrade')">
      <UiButton to="/settings/billing">{{ planName ? t('featurePage.locked.upgradeTo', { plan: planName }) : t('featurePage.locked.seePlans') }}</UiButton>
    </UiBottomBar>

    <template v-if="desk" #aside>
      <div class="p-3.5"><FeaturePlanCard :feature="feature" /></div>
    </template>
  </UiFrame>
</template>
