<script setup lang="ts">
usePageSeo('home')

const { t } = useI18n()
const localePath = useLocalePath()
const { list } = useCopy()
const problems = computed(() => list<{ title: string; body: string }>('problem.items'))
// "WhatsApp-first order operations · Egypt first": two lines beside the mark
const eyebrow = computed(() => t('hero.eyebrow').split(' · '))

const { siteUrl } = useRuntimeConfig().public
useSchema(() => [
  organization(siteUrl),
  website(siteUrl),
  softwareApplication(siteUrl, { description: t('meta.home.description'), features: FEATURE_SLUGS.map((s) => t(`features.items.${s}.title`)) }),
])
</script>

<template>
  <div>
    <!-- HERO -->
    <section class="band border-t-0">
      <div class="wrap grid grid-cols-1 items-center gap-9 pt-8 pb-11 lg:grid-cols-2 lg:gap-14 lg:pt-14 lg:pb-18">
        <div>
          <div class="mb-2.5 flex items-center gap-3 lg:mb-3.5 lg:gap-4.5">
            <TrikMark3D :size="164" class="max-lg:hidden" />
            <TrikMark3D :size="92" still class="lg:hidden" />
            <p class="text-[13.5px] leading-[1.45] font-semibold text-soft lg:text-[14.5px]">
              <template v-for="(line, i) in eyebrow" :key="i"><br v-if="i">{{ line }}</template>
            </p>
          </div>
          <h1 class="font-display text-[42px] leading-[1.25] font-bold tracking-[-0.04em] lg:text-[76px] lg:leading-[1.02] rtl:lg:text-[68px] rtl:lg:leading-[1.25]">
            {{ t('hero.line1') }}<br>
            <span class="text-indigo">{{ t('hero.line2') }}</span>
          </h1>
          <p class="mt-4.5 mb-5.5 max-w-[34em] text-[17px] text-soft lg:mt-6 lg:mb-7 lg:text-[19px]">{{ t('hero.sub') }}</p>
          <div class="flex flex-wrap gap-3">
            <StartButton size="lg" magnetic class="max-sm:flex-auto" />
            <UiButton :to="localePath('/how-it-works')" variant="ghost" size="lg" class="max-sm:flex-auto">{{ t('cta.seeHow') }}</UiButton>
          </div>
          <p class="mt-4.5 text-[14.5px] text-muted">{{ t('hero.note') }}</p>
        </div>

        <HeroChat />
      </div>
    </section>

    <RoadSection />

    <!-- LIVE BOARD -->
    <section class="band">
      <div class="wrap grid grid-cols-1 items-center gap-7 py-13 lg:grid-cols-2 lg:gap-14 lg:py-20">
        <div>
          <h2 v-reveal class="h-section">{{ t('board.title') }}</h2>
          <p v-reveal="80" class="mt-3.5 text-soft lg:mt-4.5">{{ t('board.sub') }}</p>
        </div>
        <div v-reveal="120">
          <BoardDemo />
        </div>
      </div>
    </section>

    <!-- CALCULATOR -->
    <section id="calculator" class="wrap py-13 md:py-22">
      <div class="grid grid-cols-1 items-end gap-3.5 lg:grid-cols-2 lg:gap-14">
        <h2 v-reveal class="h-section">{{ t('calc.title') }}</h2>
        <p v-reveal="80" class="text-soft">{{ t('calc.sub') }}</p>
      </div>
      <div v-reveal="120" class="mt-7 md:mt-10">
        <RefusalCalculator />
      </div>
    </section>

    <!-- PROBLEM -->
    <section class="border-t border-line">
      <div class="wrap pt-13 pb-10 md:pt-22 md:pb-16">
        <h2 v-reveal class="h-section mb-6 max-w-[18em] md:mb-8">{{ t('problem.title') }}</h2>
        <div v-for="(p, i) in problems" :key="i" v-reveal="i * 70" class="grid grid-cols-1 gap-1.5 border-t border-line py-5 md:grid-cols-[1fr_1.4fr] md:gap-6 md:py-6">
          <h3 class="font-display text-[19px] font-bold md:text-[21px]">{{ p.title }}</h3>
          <p class="text-muted">{{ p.body }}</p>
        </div>
      </div>
    </section>

    <!-- FEATURES -->
    <section class="wrap pt-3 pb-13 md:pt-6 md:pb-22">
      <h2 v-reveal class="h-section mb-6 md:mb-8">{{ t('features.title') }}</h2>
      <FeatureGrid />
    </section>

    <CtaBand home />
  </div>
</template>
