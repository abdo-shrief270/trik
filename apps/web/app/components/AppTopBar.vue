<script setup lang="ts">
/**
 * The phone top bar (below `md`) of a page that is not built on UiFrame yet: the workspace (tap to switch),
 * mentions and Help. A page on UiFrame brings its own header, and the layout leaves this one out.
 */
const { t, locale } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
// Notes that mention this person (#62): the bell opens the list in the inbox.
const { count: mentions } = useMentionCount()
const showMentions = computed(() => can('inbox.conversations.view') && enabled('inbox'))
</script>

<template>
  <header class="flex shrink-0 items-center gap-1 border-b border-line bg-surface ps-3 pe-1 pt-[env(safe-area-inset-top)]" :aria-label="t('shell.workspace')">
    <div class="flex h-13 min-w-0 flex-1 items-center"><WorkspaceSwitcher variant="bar" class="min-w-0 max-w-full" /></div>
    <NuxtLink
      v-if="showMentions"
      :to="{ path: '/inbox', query: { mentions: '1' } }"
      class="relative grid size-11 shrink-0 place-items-center rounded-control text-muted hover:bg-surface-hover hover:text-ink"
      :aria-label="mentions ? t('inbox.mentions.buttonUnread', { n: formatNumber(mentions, locale) }) : t('inbox.mentions.title')"
    >
      <UiIcon name="bell" :size="20" />
      <span v-if="mentions" class="absolute end-1 top-1.5" aria-hidden="true"><UiBadge tone="indigo" :count="mentions" /></span>
    </NuxtLink>
    <HelpMenu variant="icon" />
  </header>
</template>
