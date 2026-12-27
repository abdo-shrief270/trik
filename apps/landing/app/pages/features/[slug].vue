<script setup lang="ts">
const route = useRoute()
const slug = computed(() => String(route.params.slug))
if (!isFeatureSlug(slug.value)) {
  throw createError({ statusCode: 404, statusMessage: 'Not found', fatal: true })
}

const { t } = useI18n()
const localePath = useLocalePath()
const { list } = useCopy()
const feature = computed(() => slug.value as FeatureSlug)
const points = computed(() => list<{ title: string; body: string }>(`features.items.${feature.value}.points`))
const others = computed(() => FEATURE_SLUGS.filter((s) => s !== feature.value))

usePageSeo('features', {
  title: `${t(`features.items.${feature.value}.title`)} · ${t('brand.name')}`,
  description: t(`features.items.${feature.value}.sub`),
  image: feature.value,
})
</script>

<template>
  <div>
    <section class="wrap pt-7 pb-9 lg:pt-11 lg:pb-12">
      <NuxtLink :to="localePath('/features')" class="inline-flex min-h-11 items-center gap-1.5 text-[15px] font-semibold text-indigo hover:underline">
        <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6" /></svg>
        {{ t('nav.features') }}
      </NuxtLink>
      <div class="mt-3 grid grid-cols-1 items-end gap-6 lg:mt-5 lg:grid-cols-[1.3fr_1fr] lg:gap-14">
        <div>
          <p class="eyebrow mb-3.5">{{ t(`features.items.${feature}.eyebrow`) }}</p>
          <h1 class="h-page max-w-[12em]">{{ t(`features.items.${feature}.headline`) }}</h1>
          <p class="mt-4 max-w-[34em] text-[17px] text-soft lg:mt-5 lg:text-[19px]">{{ t(`features.items.${feature}.sub`) }}</p>
        </div>
        <div class="flex flex-wrap gap-3 max-sm:flex-col lg:justify-end">
          <StartButton :context="t(`features.items.${feature}.title`)" size="lg" magnetic />
          <UiButton :to="localePath('/how-it-works')" variant="ghost" size="lg">{{ t('cta.seeHow') }}</UiButton>
        </div>
      </div>
    </section>

    <section class="band">
      <div class="wrap pt-9 pb-9 lg:pt-14 lg:pb-16">
        <figure>
          <!-- a product screen from 1024 px, the compact card on a phone -->
          <FeatureScreen :key="feature" :slug="feature" class="desk:-mx-8 max-lg:hidden" />
          <FeatureVisual :key="`${feature}-card`" :slug="feature" pins class="lg:hidden" />
          <figcaption class="mt-3 flex items-baseline gap-3 text-[14.5px] text-muted desk:-mx-8 desk:px-8"><span class="chip chip-out bg-surface max-lg:hidden">{{ t('board.sample') }}</span>{{ t('features.sampleNote') }}</figcaption>
        </figure>
        <ol class="mt-6 grid grid-cols-1 border-line max-lg:border-b lg:mt-9 lg:grid-cols-3 lg:gap-10">
          <li v-for="(p, i) in points" :key="i" v-reveal="i * 80" class="flex gap-3.5 max-lg:border-t max-lg:border-line max-lg:py-4">
            <span class="mt-0.5 grid size-7 flex-none place-items-center rounded-full bg-indigo text-[14px] font-bold text-white" dir="ltr" aria-hidden="true">{{ i + 1 }}</span>
            <div>
              <h2 class="font-display text-[19px] leading-snug font-bold lg:text-[21px]">{{ p.title }}</h2>
              <p class="mt-1.5 text-[16px] text-muted">{{ p.body }}</p>
            </div>
          </li>
        </ol>
      </div>
    </section>

    <section class="wrap py-9 lg:py-20">
      <h2 v-reveal class="mb-4 font-display text-[24px] leading-[1.3] font-bold lg:mb-8 lg:text-[34px]">{{ t('features.title') }}</h2>
      <ul class="border-b border-line">
        <li v-for="(s, i) in others" :key="s" v-reveal="i * 60" class="relative grid grid-cols-[1fr_auto] items-center gap-x-6 border-t border-line py-3 lg:grid-cols-[1fr_1.6fr_auto]">
          <h3 class="text-[17px] font-semibold lg:font-display lg:text-[21px] lg:font-bold">{{ t(`features.items.${s}.title`) }}</h3>
          <p class="text-[14.5px] text-muted max-lg:col-start-1 lg:text-[16px]">{{ t(`features.items.${s}.short`) }}</p>
          <!-- on a phone the whole row is the link, with a chevron -->
          <MoreLink :to="localePath(`/features/${s}`)" :about="t(`features.items.${s}.about`)" class="max-lg:col-start-2 max-lg:row-span-2 max-lg:row-start-1 max-lg:static max-lg:after:absolute max-lg:after:inset-0"><span class="max-lg:sr-only">{{ t('cta.learnMore') }}</span></MoreLink>
        </li>
      </ul>
    </section>

    <CtaBand />
  </div>
</template>
