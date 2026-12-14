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

usePageSeo('help', { title: `${guide.title} · ${t('help.eyebrow')} · ${t('brand.name')}`, description: guide.description })

const date = computed(() => formatHelpDate(guide.updated, locale.value))
const position = guides.value.findIndex((g) => g.slug === slug)
const previous = guides.value[position - 1]
const next = guides.value[position + 1]
const related = computed(() => pick(guide.related))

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
const current = ref(guide.headings[0]?.id ?? '')
const article = useTemplateRef<HTMLElement>('article')
function markCurrent() {
  // the last heading that has reached the top of the reading area (under the fixed header)
  const passed = [...(article.value?.querySelectorAll<HTMLElement>('h2[id], h3[id]') ?? [])].filter((el) => el.getBoundingClientRect().top <= 140)
  current.value = passed.at(-1)?.id ?? guide?.headings[0]?.id ?? ''
}
useEventListener('scroll', useThrottleFn(markCurrent, 100, true), { passive: true })
onMounted(markCurrent)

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
    <section class="px-5 pt-32 pb-8 sm:px-8 sm:pt-40">
      <div class="mx-auto max-w-6xl">
        <nav :aria-label="t('help.breadcrumb')" class="text-sm font-semibold">
          <ol class="flex flex-wrap items-center gap-2">
            <li><NuxtLink :to="localePath('/help')" class="text-indigo hover:underline">{{ t('help.eyebrow') }}</NuxtLink></li>
            <li aria-hidden="true" class="text-muted">›</li>
            <li class="text-muted" aria-current="page">{{ guide.title }}</li>
          </ol>
        </nav>
        <h1 ref="heading" tabindex="-1" class="mt-6 max-w-4xl font-display focus:outline-none text-[clamp(34px,5vw,60px)] leading-[1.1] font-bold tracking-[-0.03em]">{{ guide.title }}</h1>
        <p class="mt-5 max-w-3xl text-xl leading-relaxed text-muted">{{ guide.description }}</p>
        <p class="mt-5 text-sm text-muted"><time :datetime="guide.updated">{{ t('help.guide.updated', { date }) }}</time></p>
      </div>
    </section>

    <section class="px-5 pb-24 sm:px-8">
      <div class="mx-auto grid max-w-6xl grid-cols-1 gap-8 lg:grid-cols-[240px_minmax(0,1fr)] lg:gap-12">
        <!-- Contents: beside the text and sticky on wide screens, a closed fold above it on a phone. -->
        <nav :aria-label="t('help.guide.contents')" class="lg:sticky lg:top-28 lg:max-h-[calc(100dvh-9rem)] lg:self-start lg:overflow-y-auto">
          <details class="group rounded-2xl border border-line bg-surface lg:hidden">
            <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-5 font-semibold [&::-webkit-details-marker]:hidden">
              {{ t('help.guide.contents') }}
              <svg class="size-4 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
            </summary>
            <ol class="border-t border-line px-5 py-3">
              <li v-for="h in guide.headings" :key="h.id">
                <a :href="`#${h.id}`" class="block py-2 text-muted hover:text-ink" :class="h.level === 3 ? 'ps-4 text-sm' : ''">{{ h.text }}</a>
              </li>
            </ol>
          </details>
          <div class="hidden lg:block">
            <h2 class="text-sm font-semibold text-muted">{{ t('help.guide.contents') }}</h2>
            <ol class="mt-4 border-s border-line text-body">
              <li v-for="h in guide.headings" :key="h.id">
                <a
                  :href="`#${h.id}`"
                  :aria-current="current === h.id ? 'location' : undefined"
                  class="-ms-px block border-s-2 py-1.5 transition-colors hover:text-ink"
                  :class="[h.level === 3 ? 'ps-7 text-sm' : 'ps-4', current === h.id ? 'border-indigo font-semibold text-ink' : 'border-transparent text-muted']"
                >{{ h.text }}</a>
              </li>
            </ol>
          </div>
        </nav>

        <div class="min-w-0 max-w-3xl">
          <!-- eslint-disable-next-line vue/no-v-html -- our own Markdown from docs/guides, rendered at build time -->
          <article ref="article" class="help-prose" @click="onProseClick" v-html="html" />

          <HelpFeedback :slug="slug" class="mt-10" />

          <section v-if="related.length" class="mt-12 border-t border-line pt-8" aria-labelledby="help-related">
            <h2 id="help-related" class="font-display text-2xl font-bold tracking-[-0.02em]">{{ t('help.guide.related') }}</h2>
            <ul class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
              <li v-for="g in related" :key="g.slug">
                <NuxtLink :to="guideLink(g.slug)" class="flex h-full flex-col rounded-2xl border border-line bg-surface p-5 transition-colors hover:border-indigo/40">
                  <span class="font-bold">{{ g.title }}</span>
                  <span class="mt-1 text-sm text-muted">{{ g.description }}</span>
                </NuxtLink>
              </li>
            </ul>
          </section>

          <!-- Previous sits at the start of the line and Next at the end in both directions; the arrows flip in Arabic. -->
          <nav v-if="previous || next" :aria-label="t('help.guide.pager')" class="mt-10 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <NuxtLink v-if="previous" :to="guideLink(previous.slug)" rel="prev" class="group flex items-center gap-4 rounded-2xl border border-line bg-surface p-5 transition-colors hover:border-indigo/40" @click="focusHeading = true">
              <svg class="size-5 shrink-0 text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6" /></svg>
              <span class="min-w-0">
                <span class="block text-sm text-muted">{{ t('help.guide.previous') }}</span>
                <span class="block font-bold">{{ previous.title }}</span>
              </span>
            </NuxtLink>
            <NuxtLink v-if="next" :to="guideLink(next.slug)" rel="next" class="group flex items-center justify-between gap-4 rounded-2xl border border-line bg-surface p-5 text-end transition-colors hover:border-indigo/40 sm:col-start-2" @click="focusHeading = true">
              <span class="min-w-0 flex-1">
                <span class="block text-sm text-muted">{{ t('help.guide.next') }}</span>
                <span class="block font-bold">{{ next.title }}</span>
              </span>
              <svg class="size-5 shrink-0 text-indigo rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
            </NuxtLink>
          </nav>

          <HelpSupport class="mt-10" :hide-guide="slug === HELP_SUPPORT_GUIDE" />
        </div>
      </div>
    </section>
  </div>
</template>
