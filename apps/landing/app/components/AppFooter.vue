<script setup lang="ts">
const { t } = useI18n()
const localePath = useLocalePath()
const year = new Date().getFullYear()
// Contact is a WhatsApp chat too (no public email address yet).
const { startLink } = useStart()
const contact = computed(() => startLink())
</script>

<template>
  <footer class="border-t border-line bg-surface-page">
    <div class="wrap pt-10 pb-7 md:pt-14">
      <div class="grid grid-cols-1 gap-8 md:grid-cols-[2fr_1fr_1fr] md:gap-12">
        <div>
          <NuxtLink :to="localePath('/')" class="inline-flex items-center gap-2.5 text-[21px] font-bold tracking-[-0.02em] text-text" dir="ltr" :aria-label="t('brand.name')">
            <BrandMark tone="tile" :size="32" />
            <span lang="en" class="font-sans">Trik</span>
          </NuxtLink>
          <p class="mt-3.5 max-w-[24em] text-[15px] text-muted">{{ t('footer.tagline') }}</p>
        </div>
        <div>
          <h2 class="text-[14.5px] font-semibold tracking-normal text-muted">{{ t('footer.product') }}</h2>
          <ul class="mt-1.5 text-[15px]">
            <li v-for="slug in FEATURE_SLUGS" :key="slug">
              <NuxtLink :to="localePath(`/features/${slug}`)" class="foot-link">{{ t(`features.items.${slug}.title`) }}</NuxtLink>
            </li>
            <li><NuxtLink :to="localePath('/pricing')" class="foot-link">{{ t('nav.pricing') }}</NuxtLink></li>
          </ul>
        </div>
        <div>
          <h2 class="text-[14.5px] font-semibold tracking-normal text-muted">{{ t('footer.company') }}</h2>
          <ul class="mt-1.5 text-[15px]">
            <li><NuxtLink :to="localePath('/how-it-works')" class="foot-link">{{ t('nav.howItWorks') }}</NuxtLink></li>
            <li><NuxtLink :to="localePath('/help')" class="foot-link">{{ t('nav.help') }}</NuxtLink></li>
            <li>
              <NuxtLink :to="contact.to" :target="contact.external ? '_blank' : undefined" :rel="contact.external ? 'noopener' : undefined" class="foot-link">
                {{ t('footer.contact') }}
              </NuxtLink>
            </li>
          </ul>
        </div>
      </div>

      <div class="mt-10 flex flex-wrap items-center justify-between gap-x-6 gap-y-1 border-t border-line pt-3 text-[14.5px] text-muted md:mt-12">
        <span>{{ t('footer.rights', { year }) }}</span>
        <nav :aria-label="t('footer.legal')" class="flex gap-6">
          <NuxtLink :to="localePath('/privacy')" class="foot-link !text-muted hover:!text-text">{{ t('footer.privacy') }}</NuxtLink>
          <NuxtLink :to="localePath('/terms')" class="foot-link !text-muted hover:!text-text">{{ t('footer.terms') }}</NuxtLink>
        </nav>
      </div>
    </div>
  </footer>
</template>

<style scoped>
/* 9 px between links as drawn, on a 44 px touch row on phones */
.foot-link { display: inline-flex; align-items: center; min-height: 44px; color: var(--trik-surface-text); }
.foot-link:hover { text-decoration: underline; text-underline-offset: 3px; }
@media (pointer: fine) { .foot-link { min-height: 33px; } }
</style>
