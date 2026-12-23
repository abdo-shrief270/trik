<script setup lang="ts">
import type { NuxtError } from '#app'

defineProps<{ error: NuxtError }>()
const { t } = useI18n()
const localePath = useLocalePath()
// error.vue replaces app.vue, so it sets the language and direction itself (the static /404.html is Arabic)
const { locale, localeProperties } = useI18n()
useHead({ title: () => t('notFound.title'), htmlAttrs: { lang: () => localeProperties.value.language ?? locale.value, dir: () => localeProperties.value.dir ?? 'ltr' } })

const links = computed(() => [
  { to: localePath('/features'), label: t('nav.features') },
  { to: localePath('/how-it-works'), label: t('nav.howItWorks') },
  { to: localePath('/pricing'), label: t('nav.pricing') },
  { to: localePath('/help'), label: t('nav.help') },
])
</script>

<template>
  <NuxtLayout>
    <section class="wrap grid grid-cols-1 items-center gap-8 py-10 lg:grid-cols-[1.1fr_1fr] lg:gap-14 lg:py-20">
      <!-- The drawing comes first on a phone. -->
      <div class="flex flex-col items-center gap-3 lg:order-2" role="img" :aria-label="t('notFound.art')">
        <TrikMark3D :size="400" outline class="max-lg:hidden" />
        <TrikMark3D :size="250" outline class="lg:hidden" />
        <p class="flex items-center gap-5 text-[16px] font-semibold" aria-hidden="true">
          <span class="text-muted">{{ t('notFound.sent') }}</span>
          <span class="text-soft">{{ t('notFound.read') }}</span>
          <span class="rounded-control border border-dashed border-line-strong px-2.5 py-0.5 text-muted">{{ t('notFound.not') }}</span>
        </p>
      </div>
      <div>
        <p class="text-[19px] font-semibold text-muted" dir="ltr">{{ error.statusCode }}</p>
        <h1 class="h-page mt-2 max-w-[10em]">{{ t('notFound.title') }}</h1>
        <p class="mt-4 text-[17px] text-soft lg:text-[19px]">{{ t('notFound.body') }}</p>
        <UiButton :to="localePath('/')" size="lg" class="mt-7 max-sm:w-full">{{ t('notFound.back') }}</UiButton>
        <nav :aria-label="t('nav.menu')" class="mt-6 border-line max-sm:border-b sm:mt-8 sm:flex sm:flex-wrap sm:gap-x-6 sm:border-t sm:pt-3 lg:max-w-[590px]">
          <NuxtLink v-for="l in links" :key="l.to" :to="l.to" class="flex min-h-11 items-center justify-between text-[16px] font-semibold text-text max-sm:border-t max-sm:border-line sm:inline-flex sm:text-indigo sm:hover:underline">
            {{ l.label }}
            <svg class="size-4 text-indigo sm:hidden rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
          </NuxtLink>
        </nav>
      </div>
    </section>
  </NuxtLayout>
</template>
