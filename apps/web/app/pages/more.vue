<script setup lang="ts">
/**
 * The More page: what the phone's More sheet holds, as a page with its own address (a link from a guide, a
 * bookmark, the browser's back button). Nothing links to it on a wide screen, where the rail has all of it.
 */
const { t } = useI18n()
const session = useSessionStore()
useHead({ title: () => `${t('nav.more')} · ${t('brand.name')}` })
</script>

<template>
  <UiPage width="form">
    <UiPageHeader :title="t('nav.more')" />
    <div class="mb-2 flex min-w-0 items-center gap-3 rounded-card border border-line bg-surface px-3.5 py-3">
      <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="md" />
      <div class="min-w-0">
        <p class="truncate font-semibold">{{ session.user?.name }}</p>
        <p class="truncate text-caption text-muted" dir="ltr">{{ session.user?.email }}</p>
      </div>
    </div>
    <AppMore />
  </UiPage>
</template>
