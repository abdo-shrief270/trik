<script setup lang="ts">
/**
 * A legal page (privacy policy, terms) from the copy in i18n/locales: `legal.<doc>.sections`, each a title with
 * paragraphs and bullet items. The version and date change whenever the text does (#175).
 */
const props = defineProps<{ doc: 'privacy' | 'terms'; updated: string; version: string }>()

interface Section { title: string; paragraphs: string[]; items: string[] }

const { t, locale } = useI18n()
const localePath = useLocalePath()
const { list } = useCopy()
const sections = computed(() => list<Section>(`legal.${props.doc}.sections`))
const date = computed(() =>
  new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB', { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${props.updated}T00:00:00Z`)),
)
const other = computed(() => (props.doc === 'privacy' ? 'terms' : 'privacy'))
const anchor = (i: number) => `section-${i + 1}`
const { startLink } = useStart()
const contact = computed(() => startLink())
</script>

<template>
  <div>
    <section class="band border-t-0">
      <div class="wrap grid grid-cols-1 items-end gap-6 py-9 lg:grid-cols-[1fr_auto] lg:gap-14 lg:py-14">
        <div>
          <p class="eyebrow mb-3">{{ t(`legal.${doc}.eyebrow`) }}</p>
          <h1 class="font-display text-[34px] leading-[1.2] font-bold tracking-[-0.03em] lg:text-[52px] lg:leading-[1.08]">{{ t(`legal.${doc}.title`) }}</h1>
          <p class="mt-3.5 max-w-[32em] text-[17px] text-soft lg:text-[19px]">{{ t(`legal.${doc}.intro`) }}</p>
        </div>
        <dl class="grid grid-cols-[auto_1fr] gap-x-5 gap-y-1.5 text-[14.5px] lg:min-w-[250px]">
          <dt class="text-muted">{{ t('legal.updatedLabel') }}</dt>
          <dd class="font-semibold"><time :datetime="updated">{{ date }}</time></dd>
          <dt class="text-muted">{{ t('legal.versionLabel') }}</dt>
          <dd class="font-semibold" dir="ltr">{{ version }}</dd>
          <dt class="self-center text-muted">{{ t('legal.alsoRead') }}</dt>
          <dd><NuxtLink :to="localePath(`/${other}`)" class="inline-flex min-h-11 items-center font-semibold text-indigo hover:underline lg:min-h-0">{{ t(`legal.${other}.title`) }}</NuxtLink></dd>
        </dl>
      </div>
    </section>

    <section class="wrap py-8 lg:py-14">
      <div class="grid grid-cols-1 gap-7 lg:grid-cols-[260px_minmax(0,760px)] lg:gap-18">
        <!-- Contents: beside the text on wide screens, a closed fold above it on a phone. -->
        <nav :aria-label="t('legal.contents')" class="lg:sticky lg:top-24 lg:max-h-[calc(100dvh-8rem)] lg:self-start lg:overflow-y-auto">
          <details class="card group lg:hidden">
            <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 font-semibold [&::-webkit-details-marker]:hidden">
              <span>{{ t('legal.contents') }} · <span dir="ltr">{{ sections.length }}</span></span>
              <svg class="size-4 transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
            </summary>
            <ol class="border-t border-line px-4 py-2">
              <li v-for="(s, i) in sections" :key="i">
                <a :href="`#${anchor(i)}`" class="flex min-h-11 items-center gap-3 text-[15px] text-soft hover:text-text"><span class="w-5 flex-none text-muted" dir="ltr">{{ i + 1 }}</span>{{ s.title }}</a>
              </li>
            </ol>
          </details>
          <div class="hidden lg:block">
            <h2 class="text-[14.5px] font-semibold tracking-normal text-muted">{{ t('legal.contents') }}</h2>
            <ol class="mt-3 text-[14.5px]">
              <li v-for="(s, i) in sections" :key="i">
                <a :href="`#${anchor(i)}`" class="flex gap-3 py-1.5 text-soft transition-colors hover:text-text"><span class="w-5 flex-none text-muted" dir="ltr">{{ i + 1 }}</span>{{ s.title }}</a>
              </li>
            </ol>
          </div>
        </nav>

        <article class="prose min-w-0">
          <section v-for="(s, i) in sections" :id="anchor(i)" :key="i" class="scroll-mt-24 border-t border-line py-8 first:border-t-0 first:pt-0">
            <h2 class="font-display text-[21px] leading-snug font-bold lg:text-[24px]"><span class="me-2.5 font-normal text-muted" dir="ltr">{{ i + 1 }}</span>{{ s.title }}</h2>
            <p v-for="(p, j) in s.paragraphs" :key="`p${j}`">{{ p }}</p>
            <ul v-if="s.items.length">
              <li v-for="(item, j) in s.items" :key="`i${j}`">{{ item }}</li>
            </ul>
          </section>

          <aside class="mt-2 flex flex-wrap items-center justify-between gap-4 rounded-card border border-indigo-soft bg-surface-selected p-5 lg:p-6">
            <div>
              <h2 class="font-display text-[19px] font-bold">{{ t('legal.questions') }}</h2>
              <p class="!mt-1 text-[16px] text-soft">{{ t('legal.questionsBody') }}</p>
            </div>
            <UiButton :to="contact.to" chat :target="contact.external ? '_blank' : undefined" :rel="contact.external ? 'noopener' : undefined" class="max-sm:w-full">
              {{ t('legal.ask') }}
            </UiButton>
          </aside>
        </article>
      </div>
    </section>
  </div>
</template>
