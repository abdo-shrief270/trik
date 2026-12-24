<script setup lang="ts">
/**
 * The icon rail (from `md`): the mark, the work destinations with their badges, then search, mentions, help,
 * settings and the account. 60 px, light. Each icon has a tooltip and an accessible name. A destination whose
 * feature is locked or coming soon keeps its place (its page explains itself); a hidden one is not drawn.
 * Below `md` the phone tab bar replaces it (AppTabBar).
 *
 * On a page that is not built on UiFrame yet (or below 1200 px, where the side panel is folded), the workspace
 * switcher sits here under the mark: the side panel normally holds it.
 */
const props = withDefaults(defineProps<{ showWorkspace?: boolean }>(), { showWorkspace: false })
const session = useSessionStore()
const { t, locale } = useI18n()
const route = useRoute()
const { can } = usePermissions()
const { enabled, view, isNew } = useFeatures()
const command = useCommandBar()

const items = computed(() => shellNav(can, enabled, (f) => ({ view: view(f), isNew: isNew(f) })).rail)
const section = computed(() => shellSection(route.path))
const unread = computed(() => session.workspace?.badges?.unread ?? 0)
// The bell (W64): what this person was told about; where notifications are not turned on, the notes that mention them (#62).
const { total: news, notificationsOn, mentionsOn } = useNotificationCount()
const panel = useNotificationsPanel()
const n = (value: number) => formatNumber(value, locale.value)
</script>

<template>
  <UiRail :label="t('shell.main')">
    <template #logo>
      <!-- `custom`: the mark is not a navigation entry, so it must not claim aria-current beside "Home" -->
      <NuxtLink v-slot="{ href, navigate }" to="/" custom>
        <a :href="href ?? '/'" class="grid size-10 place-items-center rounded-card" :aria-label="t('brand.name')" @click="navigate"><BrandMark tone="tile" :size="32" /></a>
      </NuxtLink>
      <WorkspaceSwitcher v-if="props.showWorkspace" variant="rail" />
    </template>

    <UiRailItem
      v-for="item in items"
      :key="item.id"
      :to="item.to"
      :icon="item.icon"
      :label="t(`nav.${navLabel(item)}`)"
      :current="section === item.id"
      :badge="item.id === 'inbox' ? unread : 0"
      :badge-label="t('shell.unreadCount', { n: n(unread) })"
      :mark="item.mark === 'new' ? 'new' : undefined"
      :class="item.mark === 'locked' || item.mark === 'soon' ? 'opacity-60' : ''"
    />

    <template #bottom>
      <UiRailItem icon="search" :label="t('shell.command.open')" keys="Ctrl K" aria-haspopup="dialog" @click="command.open.value = true" />
      <UiRailItem v-if="notificationsOn || mentionsOn" icon="bell" :label="t('notify.title')" :badge="news" :badge-label="t('shell.unreadCount', { n: n(news) })" aria-haspopup="dialog" data-notify-bell @click="panel.show()" />
      <li class="list-none"><HelpMenu /></li>
      <UiRailItem to="/settings" icon="settings" :label="t('nav.settings')" :current="section === 'settings'" />
      <li class="list-none"><AccountMenu /></li>
    </template>
  </UiRail>
</template>
