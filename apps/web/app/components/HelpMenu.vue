<script setup lang="ts">
/**
 * Help: the guide for the page you are on, getting started, all guides (on the marketing site, in a new tab),
 * the keyboard shortcuts and Trik support. `variant`: `rail` (an icon of the rail) and `icon` (the phone top bar)
 * open a menu; `list` renders the same links as a grid of buttons (the phone More page).
 *
 * Guide links come from `helpUrl()` (app/utils/help.ts): add a topic there, not a URL here.
 */
const props = withDefaults(defineProps<{ variant?: 'rail' | 'icon' | 'list' }>(), { variant: 'rail' })
const route = useRoute()
const { t, locale } = useI18n()

const pageTopic = computed(() => helpTopicForPath(route.path))
const items = computed(() => [
  ...(pageTopic.value && pageTopic.value !== 'getting-started' ? [{ id: 'page', icon: 'book' as const, label: t('shell.help.page'), href: helpUrl(pageTopic.value, locale.value) }] : []),
  { id: 'start', icon: 'checkCircle' as const, label: t('shell.help.start'), href: helpUrl('getting-started', locale.value) },
  { id: 'all', icon: 'help' as const, label: t('shell.help.all'), href: helpUrl('index', locale.value) },
])
// Support remembers where the user came from (the ticket carries the page they were on).
const support = computed(() => ({ path: '/support', query: route.path.startsWith('/support') || route.path === '/more' ? {} : { from: route.path } }))
const shortcuts = useShortcutsSheet()
const tile = 'flex min-h-11 items-center gap-2 rounded-control border border-outline bg-surface px-3 text-start hover:bg-surface-hover'
</script>

<template>
  <ul v-if="props.variant === 'list'" class="grid grid-cols-2 gap-2 [&>li:last-child:nth-child(odd)]:col-span-2">
    <li v-for="item in items" :key="item.id">
      <a :href="item.href" target="_blank" rel="noopener" :class="tile">
        <UiIcon :name="item.icon" :size="16" class="shrink-0 text-muted" /><span class="min-w-0 flex-1 truncate">{{ item.label }}</span><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
    </li>
    <li>
      <NuxtLink :to="support" :class="tile"><UiIcon name="mail" :size="16" class="shrink-0 text-muted" /><span class="min-w-0 flex-1 truncate">{{ t('support.contact') }}</span></NuxtLink>
    </li>
  </ul>

  <UiMenu v-else :label="t('nav.help')" :placement="props.variant === 'rail' ? 'side-up' : 'end'" width="w-64">
    <template #trigger="{ toggle, attrs }">
      <button v-if="props.variant === 'icon'" type="button" v-bind="attrs" class="grid size-11 place-items-center rounded-control text-muted hover:bg-surface-hover hover:text-ink" :aria-label="t('nav.help')" @click="toggle">
        <UiIcon name="help" :size="20" />
      </button>
      <UiTooltip v-else :text="t('nav.help')" side="end" :describe="false">
        <button type="button" v-bind="attrs" class="relative grid size-10 place-items-center rounded-card text-muted transition-colors duration-fast hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('nav.help')" @click="toggle">
          <UiIcon name="help" :size="20" />
        </button>
      </UiTooltip>
    </template>
    <template #default="{ close }">
      <UiMenuItem v-for="item in items" :key="item.id" :icon="item.icon" :href="item.href" @click="close(false)">{{ item.label }}</UiMenuItem>
      <UiMenuItem icon="keyboard" keys="?" @click="close(); shortcuts = true">{{ t('shortcuts.title') }}</UiMenuItem>
      <UiMenuItem icon="mail" :to="support" @click="close(false)">{{ t('support.contact') }}</UiMenuItem>
    </template>
  </UiMenu>
</template>
