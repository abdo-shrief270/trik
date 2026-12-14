<script setup lang="ts">
/**
 * The frame of every settings page: the page title, the sections beside the content from `md`, and on a phone a
 * list → page pattern (/settings is the list of sections; a section page has a back link to it and its own name
 * as the title).
 *
 *   <SettingsFrame> …the section… </SettingsFrame>
 *
 * The frame renders the page's one <h1>: sections start at <h2>.
 */
const { t } = useI18n()
const route = useRoute()

/** /settings without ?section=account: on a phone, the list of sections (from `md` it is the account page). */
const list = computed(() => route.path === '/settings' && route.query.section !== 'account')
const section = computed(() => settingsSection(route.path))

// List → account page (and back) on a phone changes only the query, so the layout keeps focus where it was: on
// the link that has just disappeared. Move it to the page, as the layout does for a new path.
watch(list, async () => {
  await nextTick()
  document.getElementById('main')?.focus({ preventScroll: true })
})
</script>

<template>
  <UiPage width="page">
    <NuxtLink v-if="!list" to="/settings" class="mb-2 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-indigo hover:underline md:hidden">
      <UiIcon name="arrowStart" :size="16" />{{ t('nav.settings') }}
    </NuxtLink>
    <h1 class="font-display text-h1 font-bold tracking-tight lg:text-h1-lg">
      <span class="max-md:hidden">{{ t('nav.settings') }}</span>
      <span class="md:hidden">{{ list || !section ? t('nav.settings') : t(`settingsNav.${section}`) }}</span>
    </h1>

    <div class="mt-6 md:grid md:grid-cols-[13.75rem_minmax(0,1fr)] md:items-start md:gap-10">
      <SettingsNav :list="list" :class="list ? '' : 'max-md:hidden'" class="md:sticky md:top-6" />
      <div class="max-w-3xl min-w-0" :class="list ? 'max-md:hidden' : ''"><slot /></div>
    </div>
  </UiPage>
</template>
