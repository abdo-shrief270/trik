<script setup lang="ts">
/**
 * The phone navigation (below `md`): Home, Inbox, Confirm, Orders and More. The current tab is indigo; a count
 * sits on its icon. "More" opens the More sheet (the same content is the /more page).
 */
const more = defineModel<boolean>('more', { default: false })
const session = useSessionStore()
const { t, locale } = useI18n()
const route = useRoute()
const { can } = usePermissions()
const { enabled } = useFeatures()

const tabs = computed(() => shellNav(can, enabled).tabs)
const section = computed(() => shellSection(route.path))
const unread = computed(() => session.workspace?.badges?.unread ?? 0)
const moreCurrent = computed(() => moreIsCurrent(route.path))
const tab = 'relative flex h-tabbar flex-col items-center justify-center gap-0.5 px-1 text-micro transition-colors duration-fast focus-visible:-outline-offset-2'
const on = 'font-semibold text-indigo'
const off = 'font-medium text-muted hover:text-ink'
</script>

<template>
  <nav :aria-label="t('shell.main')" class="shrink-0 border-t border-line bg-surface pb-[env(safe-area-inset-bottom)]">
    <ul class="grid grid-cols-5">
      <li v-for="item in tabs" :key="item.id" class="min-w-0">
        <NuxtLink :to="item.to" :class="[tab, section === item.id ? on : off]" :aria-current="section === item.id ? 'page' : undefined">
          <span class="relative">
            <UiIcon :name="item.icon" :size="22" />
            <span v-if="item.id === 'inbox' && unread > 0" class="absolute -end-2.5 -top-1.5" aria-hidden="true"><UiBadge tone="alert" :count="unread" /></span>
          </span>
          <span class="max-w-full truncate">{{ t(`nav.short.${navLabel(item)}`) }}</span>
          <span v-if="item.id === 'inbox' && unread > 0" class="sr-only">, {{ t('shell.unreadCount', { n: formatNumber(unread, locale) }) }}</span>
        </NuxtLink>
      </li>
      <li class="min-w-0">
        <button type="button" class="w-full" :class="[tab, moreCurrent ? on : off]" aria-haspopup="dialog" :aria-expanded="more" @click="more = true">
          <span class="relative">
            <UiIcon name="more" :size="22" />
            <span v-if="session.unreadElsewhere > 0" class="absolute -end-1 -top-0.5 size-2.5 rounded-pill border-2 border-surface bg-indigo" aria-hidden="true" />
          </span>
          <span class="max-w-full truncate">{{ t('nav.more') }}</span>
        </button>
      </li>
    </ul>
  </nav>
</template>
