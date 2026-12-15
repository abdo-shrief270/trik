<script setup lang="ts">
/**
 * The desktop navigation (from `md`): workspace, the work destinations, then Help, Settings and the account.
 * Every entry shows its label: under the icon when compact (84 px), beside it when wide (from `lg`, the user's
 * choice, remembered on this device). Below `md` the phone tab bar replaces it (AppTabBar).
 */
const RAIL_KEY = 'trik.rail'
const session = useSessionStore()
const { t } = useI18n()
const route = useRoute()
const { can } = usePermissions()
const { enabled } = useFeatures()

const items = computed(() => shellNav(can, enabled).rail)
const section = computed(() => shellSection(route.path))
const unread = computed(() => session.workspace?.badges?.unread ?? 0)
// Notes that mention this person (#62): the bell opens the list in the inbox.
const { count: mentions } = useMentionCount()
const agent = useAgentStatus()
const showMentions = computed(() => items.value.some((i) => i.id === 'inbox'))

// Read before the first render (the app renders in the browser only), so a compact rail never starts out wide.
// Storage can be unavailable (blocked cookies, some private modes): then the rail is wide and not remembered.
function stored(): string | null {
  try { return import.meta.client ? localStorage.getItem(RAIL_KEY) : null } catch { return null }
}
const wide = ref(stored() !== 'compact')
function toggle() {
  wide.value = !wide.value
  try { localStorage.setItem(RAIL_KEY, wide.value ? 'wide' : 'compact') } catch { /* not remembered */ }
}
</script>

<template>
  <nav
    :aria-label="t('shell.main')"
    class="on-dark flex h-full w-[84px] shrink-0 flex-col gap-1 bg-ink px-2 py-3 text-white"
    :class="wide ? 'lg:w-60 lg:px-3' : ''"
  >
    <!-- `custom`: the mark is not a navigation entry, so it must not claim aria-current beside "Home" -->
    <NuxtLink v-slot="{ href, navigate }" to="/" custom>
      <a :href="href ?? '/'" class="mb-1 flex h-11 items-center justify-center gap-2.5 rounded-control" :class="wide ? 'lg:justify-start lg:px-3' : ''" :aria-label="t('brand.name')" @click="navigate">
        <BrandMark tone="ink" :size="30" />
        <span class="hidden font-display text-h2 font-bold tracking-tight" :class="wide ? 'lg:inline' : ''" lang="en" dir="ltr" aria-hidden="true">trik</span>
      </a>
    </NuxtLink>
    <WorkspaceSwitcher :wide="wide" />
    <span class="mx-2 my-1 h-px bg-white/10" aria-hidden="true" />

    <ul class="flex flex-col gap-1">
      <li v-for="item in items" :key="item.id">
        <AppRailItem
          :to="item.to"
          :icon="item.icon"
          :label="t(`nav.short.${navLabel(item)}`)"
          :current="section === item.id"
          :wide="wide"
          :badge="item.id === 'inbox' ? unread : 0"
          :badge-label="t('shell.unreadCount', { n: unread })"
        />
      </li>
    </ul>

    <ul class="mt-auto flex flex-col gap-1">
      <li v-if="showMentions">
        <AppRailItem to="/inbox?mentions=1" icon="bell" :label="t('inbox.mentions.title')" :wide="wide" :badge="mentions" :badge-label="t('inbox.mentions.buttonUnread', { n: mentions })" />
      </li>
      <li v-if="agent.available.value"><AgentStatusMenu :wide="wide" /></li>
      <li><HelpMenu :wide="wide" /></li>
      <li><AppRailItem to="/settings" icon="settings" :label="t('nav.settings')" :current="section === 'settings'" :wide="wide" /></li>
      <li><AccountMenu :wide="wide" /></li>
      <li class="max-lg:hidden">
        <button
          type="button"
          class="flex h-9 w-full items-center justify-center gap-3 rounded-control text-mist hover:bg-white/6 hover:text-white"
          :class="wide ? 'justify-start px-3 text-sm' : ''"
          :aria-label="wide ? t('shell.collapse') : t('shell.expand')"
          :aria-expanded="wide"
          @click="toggle"
        >
          <UiIcon :name="wide ? 'arrowStart' : 'chevronRight'" :size="18" />
          <span v-if="wide" aria-hidden="true">{{ t('shell.collapse') }}</span>
        </button>
      </li>
    </ul>
  </nav>
</template>
