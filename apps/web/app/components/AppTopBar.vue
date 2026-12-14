<script setup lang="ts">
/** The phone top bar (below `md`): the workspace (tap to switch) and Help. Navigation is in the tab bar below. */
const { t } = useI18n()
</script>

<template>
  <header class="on-dark flex shrink-0 items-center gap-2 bg-ink ps-3 pe-1.5 pt-[env(safe-area-inset-top)] text-white" :aria-label="t('shell.workspace')">
    <div class="flex h-14 min-w-0 flex-1 items-center"><WorkspaceSwitcher variant="bar" class="min-w-0 max-w-full" /></div>
    <HelpMenu variant="icon" />
  </header>
</template>
