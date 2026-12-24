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
 * UiRailItem brings its own `<li>`; each icon has a tooltip and an accessible name (its `label`). On a short window
 * (a small laptop) the sections scroll and the logo and `#bottom` stay, so settings and the account are always there.
 * A menu whose trigger sits among the sections would be cut off by that scroller: put it in `#logo` or `#bottom`.
 * z-nav: what opens out of the rail (the account menu, the tooltips) lies over the columns beside it. Without it a `sticky` rail is
 * a layer of its own under the next `sticky` one, and hides everything that opens from it.
 */
const props = withDefaults(defineProps<{ label: string; tone?: 'light' | 'night' }>(), { tone: 'light' })
provide(UI_RAIL_TONE, props.tone)
</script>

<template>
  <nav
    :aria-label="label"
    class="z-nav flex h-full w-rail shrink-0 flex-col items-center gap-1 border-e py-3.5"
    :class="tone === 'night' ? 'on-dark border-transparent bg-night text-mist' : 'border-line bg-surface-page text-muted'"
  >
    <div v-if="$slots.logo" class="mb-2.5 grid shrink-0 place-items-center gap-1"><slot name="logo" /></div>
    <!-- py-1: room for the first and last focus ring inside the scroller -->
    <ul class="flex min-h-11 w-full flex-col items-center gap-1 overflow-y-auto py-1 [scrollbar-width:none] [&>li]:shrink-0 [&::-webkit-scrollbar]:hidden"><slot /></ul>
    <ul v-if="$slots.bottom" class="mt-auto flex shrink-0 flex-col items-center gap-1"><slot name="bottom" /></ul>
  </nav>
</template>
