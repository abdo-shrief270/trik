<script setup lang="ts">
/**
 * The phone navigation (below `md`): Home, Inbox, Confirm, Orders and "More", which opens the sheet with the rest
 * (AppMoreSheet). White with an indigo current tab: lime is never used on a light surface.
 */
const more = defineModel<boolean>('more', { default: false })
const session = useSessionStore()
const { t } = useI18n()
const route = useRoute()
const { can } = usePermissions()
const { enabled } = useFeatures()

const tabs = computed(() => shellNav(can, enabled).tabs)
const section = computed(() => shellSection(route.path))
const unread = computed(() => session.workspace?.badges?.unread ?? 0)
const moreCurrent = computed(() => moreIsCurrent(route.path))
const tab = 'relative flex min-h-14 flex-col items-center justify-center gap-0.5 px-1 text-xs transition-colors duration-fast focus-visible:-outline-offset-3'
const on = 'font-semibold text-indigo before:absolute before:inset-x-4 before:top-0 before:h-0.5 before:rounded-chip before:bg-indigo'
const off = 'font-medium text-muted hover:text-ink'
</script>

<template>
  <nav :aria-label="t('shell.main')" class="shrink-0 border-t border-line bg-surface pb-[env(safe-area-inset-bottom)]">
    <ul class="grid grid-cols-5">
      <li v-for="item in tabs" :key="item.id" class="min-w-0">
        <NuxtLink :to="item.to" :class="[tab, section === item.id ? on : off]" :aria-current="section === item.id ? 'page' : undefined">
          <span class="relative">
            <UiIcon :name="item.icon" :size="22" />
            <span v-if="item.id === 'inbox' && unread > 0" class="absolute -end-3 -top-1.5" aria-hidden="true"><UiBadge tone="indigo" :count="unread" /></span>
          </span>
          <span class="max-w-full truncate">{{ t(`nav.short.${navLabel(item)}`) }}</span>
          <span v-if="item.id === 'inbox' && unread > 0" class="sr-only">, {{ t('shell.unreadCount', { n: unread }) }}</span>
        </NuxtLink>
      </li>
      <li class="min-w-0">
        <button type="button" class="w-full" :class="[tab, moreCurrent ? on : off]" aria-haspopup="dialog" :aria-expanded="more" @click="more = true">
          <span class="relative">
            <UiIcon name="menu" :size="22" />
            <span v-if="session.unreadElsewhere > 0" class="absolute -end-1 -top-0.5 size-2.5 rounded-full border-2 border-surface bg-indigo" aria-hidden="true" />
          </span>
          <span class="max-w-full truncate">{{ t('nav.more') }}</span>
        </button>
      </li>
    </ul>
  </nav>
</template>
