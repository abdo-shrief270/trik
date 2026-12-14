<script setup lang="ts">
/** The phone top bar (below `md`): the workspace (tap to switch) and Help. Navigation is in the tab bar below. */
const { t, locale } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
// Notes that mention this person (#62): the bell opens the list in the inbox.
const { count: mentions } = useMentionCount()
const showMentions = computed(() => can('inbox.conversations.view') && enabled('inbox'))
</script>

<template>
  <header class="on-dark flex shrink-0 items-center gap-2 bg-ink ps-3 pe-1.5 pt-[env(safe-area-inset-top)] text-white" :aria-label="t('shell.workspace')">
    <div class="flex h-14 min-w-0 flex-1 items-center"><WorkspaceSwitcher variant="bar" class="min-w-0 max-w-full" /></div>
    <NuxtLink
      v-if="showMentions"
      :to="{ path: '/inbox', query: { mentions: '1' } }"
      class="relative flex size-11 shrink-0 items-center justify-center rounded-control text-mist hover:bg-white/6 hover:text-white"
      :aria-label="mentions ? t('inbox.mentions.buttonUnread', { n: formatNumber(mentions, locale) }) : t('inbox.mentions.title')"
    >
      <UiIcon name="bell" :size="20" />
      <span v-if="mentions" class="absolute end-1 top-1 min-w-4 rounded-chip bg-indigo px-1 text-center text-micro font-semibold text-white" aria-hidden="true">{{ mentions > 99 ? '99+' : formatNumber(mentions, locale) }}</span>
    </NuxtLink>
    <HelpMenu variant="icon" />
  </header>
</template>
