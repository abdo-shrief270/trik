<script setup lang="ts">
/**
 * The icon rail: 60 px at the reading start, from `md` up (phones use the bottom tabs). The logo, the sections
 * with their badges, then (`#bottom`) help, settings and the avatar. Light in the seller app; `tone="night"` in
 * Trik HQ, so nobody mistakes one for the other.
 *
 *   <UiRail :label="t('shell.main')">
 *     <template #logo><NuxtLink to="/" :aria-label="t('brand.name')"><BrandMark tone="tile" :size="32" /></NuxtLink></template>
 *     <UiRailItem to="/inbox" icon="inbox" :label="t('nav.inbox')" :current="section === 'inbox'" :badge="unread" />
 *     <template #bottom><UiRailItem to="/settings" icon="settings" :label="t('nav.settings')" /></template>
 *   </UiRail>
 *
 * Every item is a `<li>`-less direct child: UiRailItem brings its own list item. Each icon has a tooltip and an
 * accessible name (its `label`).
 */
const props = withDefaults(defineProps<{ label: string; tone?: 'light' | 'night' }>(), { tone: 'light' })
provide(UI_RAIL_TONE, props.tone)
</script>

<template>
  <nav
    :aria-label="label"
    class="flex h-full w-rail shrink-0 flex-col items-center gap-1 border-e py-3.5"
    :class="tone === 'night' ? 'on-dark border-transparent bg-night text-mist' : 'border-line bg-surface-page text-muted'"
  >
    <div v-if="$slots.logo" class="mb-3.5 grid place-items-center"><slot name="logo" /></div>
    <ul class="flex flex-col items-center gap-1"><slot /></ul>
    <ul v-if="$slots.bottom" class="mt-auto flex flex-col items-center gap-1"><slot name="bottom" /></ul>
  </nav>
</template>
