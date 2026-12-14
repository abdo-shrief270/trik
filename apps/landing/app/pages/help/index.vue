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
    <section class="px-5 pt-36 pb-10 sm:px-8 sm:pt-44">
      <div class="mx-auto max-w-3xl">
        <p class="text-sm font-semibold tracking-[0.12em] text-indigo uppercase">{{ t('help.eyebrow') }}</p>
        <h1 class="mt-4 font-display text-[clamp(40px,6vw,72px)] leading-[1.05] font-bold tracking-[-0.04em]">{{ t('help.title') }}</h1>
        <p class="mt-6 text-xl leading-relaxed text-muted">{{ t('help.sub') }}</p>
        <HelpSearch v-model="query" class="mt-8" />
      </div>
    </section>

    <section class="px-5 pb-16 sm:px-8" aria-labelledby="help-popular">
      <div class="mx-auto max-w-7xl">
        <h2 id="help-popular" class="font-display text-2xl font-bold tracking-[-0.02em]">{{ t('help.popular') }}</h2>
        <ul class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <li v-for="g in popular" :key="g.slug">
            <NuxtLink :to="guideLink(g.slug)" class="group flex h-full flex-col rounded-2xl border border-line bg-surface p-6 transition-[transform,border-color] duration-500 ease-out-expo hover:-translate-y-1 hover:border-indigo/40">
              <span class="text-lg font-bold">{{ g.title }}</span>
              <span class="mt-2 flex-1 text-muted">{{ g.description }}</span>
              <span class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-indigo">
                {{ t('help.read') }}
                <svg class="size-4 transition-transform duration-300 group-hover:translate-x-1 rtl:-scale-x-100 rtl:group-hover:-translate-x-1" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
              </span>
            </NuxtLink>
          </li>
        </ul>
      </div>
    </section>

    <section class="bg-surface px-5 py-16 sm:px-8" aria-labelledby="help-browse">
      <div class="mx-auto max-w-7xl">
        <h2 id="help-browse" class="font-display text-2xl font-bold tracking-[-0.02em]">{{ t('help.browse') }}</h2>
        <div class="mt-8 grid grid-cols-1 gap-x-10 gap-y-12 sm:grid-cols-2 lg:grid-cols-4">
          <section v-for="c in categories" :key="c.id" :aria-labelledby="`help-cat-${c.id}`">
            <h3 :id="`help-cat-${c.id}`" class="text-lg font-bold">{{ t(`help.categories.${c.id}.title`) }}</h3>
            <p class="mt-1 text-sm text-muted">{{ t(`help.categories.${c.id}.body`) }}</p>
            <ul class="mt-4 border-t border-line">
              <li v-for="g in c.guides" :key="g.slug" class="border-b border-line">
                <NuxtLink :to="guideLink(g.slug)" class="flex items-center justify-between gap-3 py-3 font-medium text-ink transition-colors hover:text-indigo">
                  {{ g.title }}
                  <svg class="size-4 shrink-0 text-muted rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                </NuxtLink>
              </li>
            </ul>
          </section>
        </div>
      </div>
    </section>

    <section class="px-5 py-16 sm:px-8">
      <div class="mx-auto max-w-7xl">
        <HelpSupport />
      </div>
    </section>
  </div>
</template>
