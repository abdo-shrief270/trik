<script setup lang="ts">
/**
 * The layout of the sign-in pages (A1 to A7, A16): the form at the reading start, and from `lg` a quiet tinted panel
 * with a drawn chat, the 3D mark (its flat drawing where 3D steps aside) and one sentence about the product. The
 * sentence follows the page (`definePageMeta({ authPanel })`, or useAuthPanel() for a step inside a page).
 * On a phone the form sits low, near the thumb, with the mark above its title.
 */
const { t } = useI18n()
const route = useRoute()
const { state, show } = useAuthPanel()
watch(() => route.path, () => show({}))
const panel = computed(() => state.value.panel ?? route.meta.authPanel ?? null)
const topLogo = computed(() => state.value.topLogo || !!route.meta.authTopLogo)
const title = computed(() => (panel.value ? t(`auth.panel.${panel.value}.title`) : t('auth.panelTitle')))
const body = computed(() => (panel.value ? t(`auth.panel.${panel.value}.body`) : t('auth.panelBody')))
</script>

<template>
  <div class="grid min-h-dvh bg-surface lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
    <div class="flex min-w-0 flex-col px-5 py-6 sm:px-10 sm:py-7">
      <SiteHeader :logo="topLogo ? 'always' : 'wide'" />
      <!-- the drawn fields are 44 px tall on every screen here, not only on a phone -->
      <main id="main" class="mx-auto flex w-full max-w-[380px] flex-1 flex-col py-8 sm:justify-center sm:py-10 [&_.h-9]:h-11" :class="topLogo ? '' : 'max-sm:justify-end'">
        <BrandMark v-if="!topLogo" tone="tile" :size="44" class="mb-5 sm:hidden" />
        <slot />
      </main>
      <SiteFooter />
    </div>

    <aside class="relative hidden flex-col justify-center overflow-hidden border-s border-line bg-surface-selected p-10 lg:flex xl:p-20" aria-hidden="true">
      <AuthScene />
      <p class="mt-10 max-w-md font-display text-display font-bold tracking-[-0.02em]">{{ title }}</p>
      <p class="mt-2 max-w-md text-body text-muted">{{ body }}</p>
    </aside>
    <UiToaster />
  </div>
</template>
