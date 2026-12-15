<script setup lang="ts">
/**
 * "More" on the phone: everything the tab bar has no room for. Results, Settings, Help, the workspace switcher,
 * language and sign out, each one tap away. Closes when the page changes.
 */
const open = defineModel<boolean>({ default: false })
const session = useSessionStore()
const { t } = useI18n()
const { other, set: setLanguage } = useLanguage()
const route = useRoute()
const { can } = usePermissions()
const { enabled } = useFeatures()

const items = computed(() => shellNav(can, enabled).more)
const agent = useAgentStatus()
const section = computed(() => shellSection(route.path))
watch(() => route.fullPath, () => { open.value = false })

const row = 'flex min-h-12 w-full items-center gap-3 rounded-control px-3 py-2 text-start hover:bg-paper focus:bg-paper'
const heading = 'px-3 pt-4 pb-1 text-caption font-semibold text-muted'
</script>

<template>
  <UiSheet v-model="open" :title="t('nav.more')">
    <nav :aria-label="t('nav.more')" class="-mx-2 -mt-2">
      <ul>
        <li v-for="item in items" :key="item.id">
          <NuxtLink :to="item.to" :class="[row, section === item.id ? 'bg-indigo-soft font-semibold text-indigo-strong' : '']" :aria-current="section === item.id ? 'page' : undefined">
            <UiIcon :name="item.icon" :size="20" :class="section === item.id ? '' : 'text-muted'" /><span class="flex-1">{{ t(`nav.${navLabel(item)}`) }}</span>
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

      <h3 :class="heading">{{ t('nav.help') }}</h3>
      <HelpMenu variant="list" />
    </nav>

    <section v-if="agent.available.value" class="-mx-2" :aria-label="t('agentStatus.label')">
      <h3 :class="heading">{{ t('agentStatus.label') }}</h3>
      <AgentStatusMenu variant="list" />
    </section>

    <section class="-mx-2" :aria-label="t('shell.workspace')">
      <h3 :class="heading">{{ t('shell.workspace') }}</h3>
      <WorkspaceList @picked="open = false" />
    </section>

    <section class="-mx-2" :aria-label="t('shell.account')">
      <h3 :class="heading">{{ t('shell.account') }}</h3>
      <div class="flex items-center gap-3 px-3 py-2">
        <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="sm" />
        <div class="min-w-0">
          <p class="truncate font-semibold">{{ session.user?.name }}</p>
          <p class="truncate text-sm text-muted" dir="ltr">{{ session.user?.email }}</p>
        </div>
      </div>
      <button v-if="other" type="button" :class="row" @click="setLanguage(other.code)">
        <UiIcon name="globe" :size="20" class="text-muted" /><span class="flex-1" :lang="other.code">{{ other.name }}</span>
      </button>
      <button type="button" :class="row" class="text-danger hover:bg-danger-bg focus:bg-danger-bg" @click="session.signOut()">
        <UiIcon name="logout" :size="20" />{{ t('auth.signOut') }}
      </button>
    </section>
  </UiSheet>
</template>
