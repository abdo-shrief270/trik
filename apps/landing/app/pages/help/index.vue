<script setup lang="ts">
/** The Help Center's front page: search, the guides most sellers need first, then every guide by topic. */
const { t } = useI18n()
const { index, pick, guideLink } = useHelp()

usePageSeo('help', { description: index.value?.description })

const query = ref('')
const popular = computed(() => pick(HELP_POPULAR))
const categories = computed(() => HELP_CATEGORIES.map((c) => ({ id: c.id, guides: pick(c.guides) })).filter((c) => c.guides.length))
</script>

<template>
  <div>
    <section class="band border-t-0">
      <div class="wrap grid grid-cols-1 items-center gap-8 py-10 lg:grid-cols-[1.15fr_1fr] lg:gap-18 lg:py-18">
        <div>
          <p class="eyebrow mb-3.5">{{ t('help.eyebrow') }}</p>
          <h1 class="h-page">{{ t('help.title') }}</h1>
          <p class="mt-4 max-w-[30em] text-[17px] text-soft lg:mt-5 lg:text-[19px]">{{ t('help.sub') }}</p>
          <HelpSearch v-model="query" class="mt-6 max-w-[580px]" />
        </div>

        <section class="card overflow-hidden" aria-labelledby="help-popular">
          <h2 id="help-popular" class="px-5 py-4 text-[17px] font-semibold tracking-normal">{{ t('help.popular') }}</h2>
          <ol>
            <li v-for="(g, i) in popular" :key="g.slug" class="border-t border-line">
              <NuxtLink :to="guideLink(g.slug)" class="group flex gap-4 px-5 py-4 transition-colors hover:bg-surface-hover">
                <span class="w-4 flex-none pt-0.5 text-[14.5px] text-muted" dir="ltr" aria-hidden="true">{{ i + 1 }}</span>
                <span class="min-w-0 flex-1">
                  <span class="block font-semibold text-text group-hover:underline">{{ g.title }}</span>
                  <span class="mt-0.5 line-clamp-2 text-[14.5px] text-muted">{{ g.description }}</span>
                </span>
                <svg class="mt-1 size-4 flex-none text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
              </NuxtLink>
            </li>
          </ol>
        </section>
      </div>
    </section>

    <section class="wrap pt-12 pb-4 lg:pt-22" aria-labelledby="help-browse">
      <h2 id="help-browse" class="font-display text-[26px] font-bold lg:text-[34px]">{{ t('help.browse') }}</h2>
      <div class="mt-4 max-sm:border-b max-sm:border-line sm:mt-7 sm:grid sm:grid-cols-2 sm:gap-x-10 sm:gap-y-10 lg:mt-11 lg:gap-y-14 desk:grid-cols-4">
        <div v-for="(c, i) in categories" :id="`topic-${c.id}`" :key="c.id">
          <!-- a phone: one row a topic, its guides folded (native, so it works without JavaScript) -->
          <details :open="i === 0" class="group border-t border-line sm:hidden">
            <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-4 py-2.5 [&::-webkit-details-marker]:hidden">
              <span class="min-w-0">
                <span class="block text-[17px] font-semibold">{{ t(`help.categories.${c.id}.title`) }} <span class="text-[14.5px] font-normal text-muted" aria-hidden="true">{{ c.guides.length }}</span></span>
                <span class="block text-[14.5px] text-muted">{{ t(`help.categories.${c.id}.body`) }}</span>
              </span>
              <span class="grid size-8 flex-none place-items-center rounded-full border border-outline text-soft"><svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /><path d="M12 5v14" class="group-open:hidden" /></svg></span>
            </summary>
            <HelpGuideList :guides="c.guides" />
          </details>
          <section class="max-sm:hidden" :aria-labelledby="`help-cat-${c.id}`">
            <h3 :id="`help-cat-${c.id}`" class="text-[19px] font-semibold tracking-normal">{{ t(`help.categories.${c.id}.title`) }} <span class="text-[14.5px] font-normal text-muted" aria-hidden="true">{{ c.guides.length }}</span></h3>
            <p class="mt-1 text-[14.5px] text-muted desk:min-h-[4.8em]">{{ t(`help.categories.${c.id}.body`) }}</p>
            <HelpGuideList :guides="c.guides" class="mt-3" />
          </section>
        </div>
      </div>
    </section>

    <section class="wrap py-12 lg:py-18">
      <HelpSupport />
    </section>
  </div>
</template>
