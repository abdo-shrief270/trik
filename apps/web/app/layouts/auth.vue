<script setup lang="ts">
/**
 * The layout of the sign-in pages (A1 to A7): the form at the reading start, and from `lg` a quiet tinted panel
 * with the 3D mark (its flat drawing where 3D steps aside) and one sentence about the product.
 */
const { t } = useI18n()
const { other, set: setLanguage } = useLanguage()
</script>

<template>
  <div class="grid min-h-dvh bg-surface lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
    <div class="flex min-w-0 flex-col px-5 py-6 sm:px-10 sm:py-7">
      <header class="flex items-center justify-between">
        <span class="flex items-center gap-2.5" dir="ltr">
          <BrandMark tone="tile" :size="32" />
          <span class="font-display text-h1 font-bold tracking-[-0.03em]" lang="en">trik</span>
        </span>
        <UiButton v-if="other" variant="ghost" size="sm" icon="globe" class="-me-2" @click="setLanguage(other.code)"><span :lang="other.code">{{ other.name }}</span></UiButton>
      </header>
      <main id="main" class="mx-auto flex w-full max-w-[380px] flex-1 flex-col justify-center py-8 sm:py-10">
        <slot />
      </main>
    </div>

    <aside class="relative hidden flex-col justify-center border-s border-line bg-surface-selected p-12 lg:flex xl:p-20" aria-hidden="true">
      <UiTrik3D scene="mark" :size="160" />
      <p class="mt-8 max-w-md font-display text-display font-bold tracking-[-0.02em]">{{ t('auth.panelTitle') }}</p>
      <p class="mt-2 max-w-md text-body-lg text-muted">{{ t('auth.panelBody') }}</p>
    </aside>
    <UiToaster />
  </div>
</template>
