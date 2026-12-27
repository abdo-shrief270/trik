<script setup lang="ts">
/**
 * One guide from docs/guides, rendered at build time (modules/help). The heading ids are the anchors the seller
 * app links to (HELP_TOPICS in apps/web/app/utils/help.ts; tests/unit/help.spec.ts checks every one resolves).
 */
const route = useRoute()
const slug = String(route.params.slug)
const { t, locale } = useI18n()
const localePath = useLocalePath()
const { lang, guides, bySlug, pick, guideLink } = useHelp()

const guide = bySlug.value.get(slug)
const load = helpLoaders[lang.value][slug]
if (!guide || !load) {
  throw createError({ statusCode: 404, statusMessage: 'Not found', fatal: true })
}
const html = (await load()).default

usePageSeo('help', { title: `${guide.title} · ${t('help.eyebrow')} · ${t('brand.name')}`, description: guide.description, updated: guide.updated })

const date = computed(() => formatHelpDate(guide.updated, locale.value))
const position = guides.value.findIndex((g) => g.slug === slug)
const previous = guides.value[position - 1]
const next = guides.value[position + 1]
const related = computed(() => pick(guide.related))
// The topic the guide is listed under on /help, for the breadcrumb.
const category = HELP_CATEGORIES.find((c) => (c.guides as readonly string[]).includes(slug))?.id

// Links between guides are plain <a> in the rendered HTML: move between pages without a full reload.
function onProseClick(event: MouseEvent) {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
  const link = (event.target as HTMLElement).closest('a')
  const href = link?.getAttribute('href')
  if (!href || !href.startsWith('/') || link?.target === '_blank') return
  event.preventDefault()
  navigateTo(href)
}

// The contents list marks the section being read.
const article = useTemplateRef<HTMLElement>('article')
const current = useCurrentSection(article, 'h2[id], h3[id]', guide.headings[0]?.id ?? '')

// After "Previous"/"Next" the page changes under a keyboard or screen-reader user: move focus to the new h1 (not on
// a first load, a search result or a link inside the text, where the browser's own behaviour is right).
const focusHeading = useState('help-focus-h1', () => false)
const heading = useTemplateRef<HTMLElement>('heading')
onMounted(() => {
  if (!focusHeading.value) return
  focusHeading.value = false
  heading.value?.focus({ preventScroll: false })
})
</script>

<template>
  <div>
    <section class="band border-t-0">
      <div class="wrap pt-6 pb-8 lg:pt-9 lg:pb-11">
        <nav :aria-label="t('help.breadcrumb')" class="text-[14.5px]">
          <ol class="flex flex-wrap items-center gap-x-2">
            <li><NuxtLink :to="localePath('/help')" class="inline-flex min-h-11 items-center font-semibold text-indigo hover:underline lg:min-h-8">{{ t('help.eyebrow') }}</NuxtLink></li>
            <template v-if="category">
              <li aria-hidden="true" class="text-muted">›</li>
              <li><NuxtLink :to="`${localePath('/help')}#topic-${category}`" class="inline-flex min-h-11 items-center font-semibold text-indigo hover:underline lg:min-h-8">{{ t(`help.categories.${category}.title`) }}</NuxtLink></li>
            </template>
            <li aria-hidden="true" class="text-muted">›</li>
            <li class="text-muted" aria-current="page">{{ guide.title }}</li>
          </ol>
        </nav>
        <h1 ref="heading" tabindex="-1" class="mt-2 max-w-[20em] font-display text-[32px] leading-[1.35] font-bold tracking-[-0.03em] focus:outline-none lg:text-[48px] lg:leading-[1.1] rtl:lg:leading-[1.3]">{{ guide.title }}</h1>
        <p class="mt-3.5 max-w-[36em] text-[17px] text-soft lg:text-[19px]">{{ guide.description }}</p>
        <p class="mt-3.5 text-[14.5px] text-muted"><time :datetime="guide.updated">{{ t('help.guide.updated', { date }) }}</time></p>
      </div>
    </section>

    <section class="wrap py-8 lg:py-14">
      <div class="grid grid-cols-1 gap-7 lg:grid-cols-[240px_minmax(0,760px)] lg:gap-18">
        <!-- Contents: beside the text and sticky on wide screens, an open fold above it on a phone. -->
        <nav :aria-label="t('help.guide.contents')" class="lg:sticky lg:top-24 lg:max-h-[calc(100dvh-8rem)] lg:self-start lg:overflow-y-auto">
          <details open class="card group lg:hidden">
            <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 font-semibold [&::-webkit-details-marker]:hidden">
              {{ t('help.guide.contents') }}
              <svg class="size-4 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /><path d="M12 5v14" class="group-open:hidden" /></svg>
            </summary>
            <ol class="border-t border-line px-4 py-2">
              <li v-for="h in guide.headings" :key="h.id">
                <a :href="`#${h.id}`" class="flex min-h-11 items-center text-[15px] text-soft hover:text-text" :class="h.level === 3 ? 'ps-4' : ''">{{ h.text }}</a>
              </li>
            </ol>
          </details>
          <div class="hidden lg:block">
            <h2 class="text-[14.5px] font-semibold tracking-normal text-muted">{{ t('help.guide.contents') }}</h2>
            <ol class="mt-3 border-s border-line text-[14.5px]">
              <li v-for="h in guide.headings" :key="h.id">
                <a
                  :href="`#${h.id}`"
                  :aria-current="current === h.id ? 'location' : undefined"
                  class="-ms-px block border-s-2 py-1.5 transition-colors hover:text-text"
                  :class="[h.level === 3 ? 'ps-7' : 'ps-4', current === h.id ? 'border-indigo font-semibold text-text' : 'border-transparent text-muted']"
                >{{ h.text }}</a>
              </li>
            </ol>
          </div>
        </nav>

        <div class="min-w-0">
          <!-- eslint-disable-next-line vue/no-v-html -- our own Markdown from docs/guides, rendered at build time -->
          <article ref="article" class="prose help-prose" @click="onProseClick" v-html="html" />

          <HelpFeedback :slug="slug" class="mt-10" />

          <section v-if="related.length" class="mt-10" aria-labelledby="help-related">
            <h2 id="help-related" class="font-display text-[24px] font-bold">{{ t('help.guide.related') }}</h2>
            <ul class="mt-4 border-b border-line">
              <li v-for="g in related" :key="g.slug" class="border-t border-line">
                <NuxtLink :to="guideLink(g.slug)" class="group flex items-center gap-4 py-3.5">
                  <span class="min-w-0 flex-1">
                    <span class="block font-semibold text-text group-hover:underline">{{ g.title }}</span>
                    <span class="mt-0.5 block text-[14.5px] text-muted">{{ g.description }}</span>
                  </span>
                  <svg class="size-4 flex-none text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                </NuxtLink>
              </li>
            </ul>
          </section>

          <!-- Previous sits at the start of the line and Next at the end in both directions; the arrows flip in Arabic. -->
          <nav v-if="previous || next" :aria-label="t('help.guide.pager')" class="mt-8 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <NuxtLink v-if="previous" :to="guideLink(previous.slug)" rel="prev" class="card flex items-center gap-4 px-5 py-4 transition-colors hover:border-indigo-soft" @click="focusHeading = true">
              <svg class="size-4 flex-none text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6" /></svg>
              <span class="min-w-0">
                <span class="block text-[14.5px] text-muted">{{ t('help.guide.previous') }}</span>
                <span class="block font-semibold text-text">{{ previous.title }}</span>
              </span>
            </NuxtLink>
            <NuxtLink v-if="next" :to="guideLink(next.slug)" rel="next" class="card flex items-center justify-between gap-4 px-5 py-4 text-end transition-colors hover:border-indigo-soft sm:col-start-2" @click="focusHeading = true">
              <span class="min-w-0 flex-1">
                <span class="block text-[14.5px] text-muted">{{ t('help.guide.next') }}</span>
                <span class="block font-semibold text-text">{{ next.title }}</span>
              </span>
              <svg class="size-4 flex-none text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
            </NuxtLink>
          </nav>

          <HelpSupport class="mt-8" stacked :hide-guide="slug === HELP_SUPPORT_GUIDE" />
        </div>
      </div>
    </section>
  </div>
</template>
