<script setup lang="ts">
/**
 * The page frame: one set of gutters (16 / 24 / 32 px) and one of three widths, so pages stop choosing their own
 * `max-w-*` and `px-8`. `form` (720) for settings and forms, `page` (1120) by default, `wide` (1360) for tables and
 * boards, `full` for app-like screens that manage their own width.
 *
 *   <UiPage width="form">
 *     <UiPageHeader :title="t('settings.team')" />
 *     …
 *   </UiPage>
 */
withDefaults(defineProps<{ width?: 'form' | 'page' | 'wide' | 'full'; as?: string }>(), { width: 'page', as: 'div' })
</script>

<template>
  <component :is="as" class="mx-auto w-full px-gutter py-6 lg:py-10" :class="{ form: 'max-w-form', page: 'max-w-page', wide: 'max-w-wide', full: '' }[width]">
    <slot />
  </component>
</template>
