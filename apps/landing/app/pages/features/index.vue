<script setup lang="ts">
usePageSeo('features')
const { t } = useI18n()
const no = (i: number) => String(i + 1).padStart(2, '0')
</script>

<template>
  <div>
    <section class="wrap grid grid-cols-1 items-end gap-8 py-10 lg:grid-cols-[1.35fr_1fr] lg:gap-18 lg:py-18">
      <div>
        <p class="eyebrow mb-3.5">{{ t('features.eyebrow') }}</p>
        <h1 class="h-page max-w-[15em]">{{ t('features.title') }}</h1>
        <p class="mt-4 max-w-[34em] text-[17px] text-soft lg:mt-5 lg:text-[19px]">{{ t('features.sub') }}</p>
      </div>
      <nav :aria-label="t('features.jump')">
        <ol class="border-b border-line">
          <li v-for="(slug, i) in FEATURE_SLUGS" :key="slug" class="border-t border-line">
            <a :href="`#${slug}`" class="flex min-h-12 items-center gap-4 py-2.5 text-text">
              <span class="w-6 flex-none text-[14.5px] text-muted" dir="ltr">{{ no(i) }}</span>
              <strong class="flex-1 font-semibold">{{ t(`features.items.${slug}.title`) }}</strong>
              <svg class="size-4 flex-none text-indigo" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
            </a>
          </li>
        </ol>
      </nav>
    </section>

    <!-- 01: text, then its card -->
    <section :id="FEATURE_SLUGS[0]" class="band -scroll-mt-3.5">
      <div class="wrap grid grid-cols-1 items-center gap-8 py-12 lg:grid-cols-2 lg:gap-14 lg:py-20">
        <FeatureBlock :slug="FEATURE_SLUGS[0]" :index="0" />
        <div v-reveal="120"><FeatureVisual :slug="FEATURE_SLUGS[0]" /></div>
      </div>
    </section>

    <!-- 02 and 03 side by side -->
    <div class="wrap grid grid-cols-1 lg:grid-cols-2">
      <section v-for="i in [1, 2]" :id="FEATURE_SLUGS[i]" :key="i" class="flex -scroll-mt-3.5 flex-col gap-8 py-12 max-lg:border-b max-lg:border-line lg:py-20" :class="i === 1 ? 'lg:border-e lg:border-line lg:pe-10' : 'lg:ps-10'">
        <FeatureBlock :slug="FEATURE_SLUGS[i]!" :index="i" class="lg:min-h-[250px]" />
        <div v-reveal="120"><FeatureVisual :slug="FEATURE_SLUGS[i]!" /></div>
      </section>
    </div>

    <!-- 04: its card, then text -->
    <section :id="FEATURE_SLUGS[3]" class="band -scroll-mt-3.5 border-b-0 max-lg:border-t-0">
      <div class="wrap grid grid-cols-1 items-center gap-8 py-12 lg:grid-cols-[1.15fr_1fr] lg:gap-14 lg:py-20">
        <FeatureBlock :slug="FEATURE_SLUGS[3]" :index="3" class="lg:order-2" />
        <div v-reveal="120"><FeatureVisual :slug="FEATURE_SLUGS[3]" /></div>
      </div>
    </section>

    <CtaBand />
  </div>
</template>
