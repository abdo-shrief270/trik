<script setup lang="ts">
/**
 * "More" on the phone (P20): everything the tab bar has no room for. Who you are and your status, the other
 * destinations, the workspaces, help, the theme, language and sign out, each one tap away. Shown in the More sheet
 * (AppMoreSheet) and as the /more page.
 */
const emit = defineEmits<{ picked: [] }>()
const session = useSessionStore()
const { t } = useI18n()
const { other, set: setLanguage } = useLanguage()
const route = useRoute()
const { can } = usePermissions()
const adding = ref(false)
const { enabled, view, isNew } = useFeatures()

const items = computed(() => shellNav(can, enabled, (f) => ({ view: view(f), isNew: isNew(f) })).more)
const agent = useAgentStatus()
const command = useCommandBar()
/** The sheet goes first: a dialog under another one would keep the keyboard. */
async function openCommand() {
  emit('picked')
  await nextTick()
  command.open.value = true
}
const section = computed(() => shellSection(route.path))
// Notifications (X5), or the mentions alone where they are not turned on: the rail's bell, for a phone.
const { total: news, notificationsOn, mentionsOn } = useNotificationCount()
const showProducts = computed(() => view('chat_commerce') === 'on' && can('commerce.catalog.view'))
// Everything lines up with the boxes; only a row's hover and current tint reach 8 px past them.
const row = '-mx-2 flex min-h-12 w-[calc(100%+1rem)] items-center gap-3 rounded-control px-2 text-start hover:bg-surface-hover'
const heading = 'pt-4 pb-1.5 text-caption font-semibold text-muted'
const tile = 'flex min-h-11 w-full items-center justify-center gap-2 rounded-control border border-outline bg-surface px-3 hover:bg-surface-hover'
</script>

<template>
  <div>
    <!-- the command bar's place on a phone: there is no rail and no Ctrl+K -->
    <button type="button" class="mb-3 flex min-h-11 w-full items-center gap-2.5 rounded-control bg-surface-sunken px-3 text-start text-muted hover:bg-surface-hover" aria-haspopup="dialog" data-command-open @click="openCommand">
      <UiIcon name="search" :size="18" />{{ t(command.search.value ? 'shell.command.find' : 'shell.command.open') }}
    </button>
    <section v-if="agent.available.value" :aria-label="t('agentStatus.label')">
      <h3 :class="heading" class="pt-1">{{ t('agentStatus.label') }}</h3>
      <AgentStatusMenu />
    </section>

    <nav :aria-label="t('nav.more')" class="mt-2">
      <ul>
        <li v-for="item in items" :key="item.id">
          <NuxtLink :to="item.to" :class="[row, section === item.id ? 'bg-indigo-soft font-semibold text-indigo-strong' : '']" :aria-current="section === item.id ? 'page' : undefined">
            <UiIcon :name="item.icon" :size="20" :class="section === item.id ? '' : 'text-muted'" /><span class="flex-1">{{ t(`nav.${navLabel(item)}`) }}</span>
            <UiFeatureMark v-if="item.mark" :state="item.mark" />
            <UiIcon name="chevronRight" :size="16" class="text-muted" />
          </NuxtLink>
        </li>
        <!-- the catalogue has no place in the rail: on a desktop it is under Orders (W17) -->
        <li v-if="showProducts">
          <NuxtLink to="/products" :class="[row, route.path === '/products' ? 'bg-indigo-soft font-semibold text-indigo-strong' : '']" :aria-current="route.path === '/products' ? 'page' : undefined">
            <UiIcon name="box" :size="20" class="text-muted" /><span class="flex-1">{{ t('products.title') }}</span>
            <UiIcon name="chevronRight" :size="16" class="text-muted" />
          </NuxtLink>
        </li>
        <li v-if="notificationsOn || mentionsOn">
          <NuxtLink to="/notifications" :class="row">
            <UiIcon name="bell" :size="20" class="text-muted" /><span class="flex-1">{{ t('notify.title') }}</span>
            <UiBadge v-if="news" tone="alert" :count="news" />
            <UiIcon name="chevronRight" :size="16" class="text-muted" />
          </NuxtLink>
        </li>
        <li>
          <NuxtLink to="/settings" :class="[row, section === 'settings' ? 'bg-indigo-soft font-semibold text-indigo-strong' : '']" :aria-current="section === 'settings' ? 'page' : undefined">
            <UiIcon name="settings" :size="20" :class="section === 'settings' ? '' : 'text-muted'" /><span class="flex-1">{{ t('nav.settings') }}</span>
            <UiIcon name="chevronRight" :size="16" class="text-muted" />
          </NuxtLink>
        </li>
      </ul>
    </nav>

    <section :aria-label="t('shell.workspace')">
      <h3 :class="heading">{{ t('shell.workspace') }}</h3>
      <WorkspaceList class="-mx-2.5" @picked="emit('picked')" />
      <button type="button" :class="row" @click="adding = true"><UiIcon name="plus" :size="20" class="text-muted" /><span class="flex-1 text-start">{{ t('shell.addWorkspace') }}</span></button>
      <AddWorkspace v-model="adding" />
    </section>

    <section :aria-label="t('nav.help')">
      <h3 :class="heading">{{ t('nav.help') }}</h3>
      <HelpMenu variant="list" />
    </section>

    <section :aria-label="t('shell.account')">
      <h3 :class="heading">{{ t('ui.theme.label') }}</h3>
      <UiThemePicker block />
      <div class="mt-2 grid grid-cols-2 gap-2">
        <button v-if="other" type="button" :class="tile" @click="setLanguage(other.code)"><UiIcon name="globe" :size="16" class="text-muted" /><span :lang="other.code">{{ other.name }}</span></button>
        <button type="button" :class="[tile, other ? '' : 'col-span-2']" class="text-danger" @click="session.signOut()"><UiIcon name="logout" :size="16" />{{ t('auth.signOut') }}</button>
      </div>
    </section>
  </div>
</template>
