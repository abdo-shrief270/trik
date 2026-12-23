<script setup lang="ts">
/**
 * Help: the guide for the page you are on, getting started, all guides (on the marketing site, in a new tab),
 * the keyboard shortcuts, what is new, the system status and Trik support. `variant`: `rail` (an icon of the rail) and `icon` (the
 * phone top bar) open a menu; `list` renders the links as a grid of buttons (the phone More page); `rows` as a list
 * with everything (the Help page, /help).
 *
 * Guide links come from `helpUrl()` (app/utils/help.ts): add a topic there, not a URL here.
 */
const props = withDefaults(defineProps<{ variant?: 'rail' | 'icon' | 'list' | 'rows' }>(), { variant: 'rail' })
const route = useRoute()
const { t, locale } = useI18n()

// On the Help page itself "this page" is the one the person came from.
const from = computed(() => (route.path === '/help' ? (typeof route.query.from === 'string' ? route.query.from : '/help') : route.path))
const pageTopic = computed(() => helpTopicForPath(from.value))
const items = computed(() => [
  ...(pageTopic.value && pageTopic.value !== 'getting-started' ? [{ id: 'page', icon: 'book' as const, label: t('shell.help.page'), href: helpUrl(pageTopic.value, locale.value) }] : []),
  { id: 'start', icon: 'checkCircle' as const, label: t('shell.help.start'), href: helpUrl('getting-started', locale.value) },
  { id: 'all', icon: 'help' as const, label: t('shell.help.all'), href: helpUrl('index', locale.value) },
])
// Support remembers where the user came from (the ticket carries the page they were on).
const support = computed(() => ({ path: '/support', query: from.value.startsWith('/support') || ['/more', '/help'].includes(from.value) ? {} : { from: from.value } }))
const shortcuts = useShortcutsSheet()
const { status: statusHref } = useSiteLinks()
const { overall, load: loadStatus } = useTrikStatus()
const { entries: news, unread, load: loadNews, show: showNews } = useWhatsNew()
function ask() {
  void loadStatus()
  void loadNews()
}
onMounted(() => { if (props.variant === 'rows') ask() })
const version = useRuntimeConfig().public.appVersion as string
const active = computed(() => route.path === '/support' || route.path.startsWith('/support/'))
const rowClass = 'flex min-h-12 w-full items-center gap-3 px-gutter py-2 text-start hover:bg-surface-hover'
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
    <li>
      <NuxtLink :to="{ path: '/help', query: ['/more', '/help'].includes(route.path) ? {} : { from: route.path } }" :class="tile"><UiIcon name="keyboard" :size="16" class="shrink-0 text-muted" /><span class="min-w-0 flex-1 truncate">{{ t('shell.help.more') }}</span></NuxtLink>
    </li>
  </ul>

  <div v-else-if="props.variant === 'rows'">
    <ul class="divide-y divide-line-soft border-b border-line-soft">
      <li v-for="item in items" :key="item.id">
        <a :href="item.href" target="_blank" rel="noopener" :class="rowClass"><UiIcon :name="item.icon" :size="18" class="text-muted" /><span class="min-w-0 flex-1">{{ item.label }}</span><UiIcon name="externalLink" :size="14" class="text-muted" /><span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </li>
      <li v-if="news.length">
        <button type="button" :class="rowClass" aria-haspopup="dialog" data-whats-new @click="showNews"><UiIcon name="sparkle" :size="18" class="text-muted" /><span class="min-w-0 flex-1">{{ t('shell.help.whatsNew') }}</span><UiChip v-if="unread" tone="info">{{ t('shell.help.whatsNewCount', { n: formatNumber(unread, locale) }) }}</UiChip><UiIcon name="chevronRight" :size="16" class="text-muted" /></button>
      </li>
      <li v-if="statusHref">
        <a :href="statusHref" target="_blank" rel="noopener" :class="rowClass"><UiIcon name="activity" :size="18" class="text-muted" /><span class="min-w-0 flex-1">{{ t('shell.help.status') }}</span><UiChip v-if="overall" :tone="STATUS_CHIP[overall]">{{ t(`shell.help.states.${overall}`) }}</UiChip><span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </li>
      <li>
        <button type="button" :class="rowClass" aria-haspopup="dialog" data-shortcuts @click="shortcuts = true"><UiIcon name="keyboard" :size="18" class="text-muted" /><span class="min-w-0 flex-1">{{ t('shortcuts.title') }}<span class="block text-caption text-muted">{{ t('shell.help.shortcutsHint') }}</span></span><UiIcon name="chevronRight" :size="16" class="text-muted" /></button>
      </li>
      <li>
        <NuxtLink :to="support" :class="rowClass"><UiIcon name="mail" :size="18" class="text-muted" /><span class="min-w-0 flex-1">{{ t('support.contact') }}</span><UiIcon name="chevronRight" :size="16" class="text-muted" /></NuxtLink>
      </li>
    </ul>
    <p v-if="version" class="px-gutter py-4 text-center text-caption text-muted">{{ t('shell.help.version', { version }) }}</p>
  </div>

  <UiMenu v-else :label="t('nav.help')" :placement="props.variant === 'rail' ? 'side-up' : 'end'" width="w-64">
    <template #trigger="{ toggle, attrs }">
      <button v-if="props.variant === 'icon'" type="button" v-bind="attrs" class="grid size-11 place-items-center rounded-control text-muted hover:bg-surface-hover hover:text-ink" :aria-label="t('nav.help')" @click="ask(); toggle()">
        <UiIcon name="help" :size="20" />
      </button>
      <UiTooltip v-else :text="t('nav.help')" side="end" :describe="false">
        <button type="button" v-bind="attrs" data-help class="relative grid size-10 place-items-center rounded-card transition-colors duration-fast hit-44" :class="active ? 'bg-indigo-soft text-indigo' : 'text-muted hover:bg-surface-hover hover:text-ink'" :aria-label="t('nav.help')" @click="ask(); toggle()">
          <UiIcon name="help" :size="20" />
        </button>
      </UiTooltip>
    </template>
    <template #default="{ close }">
      <UiMenuItem v-for="item in items" :key="item.id" :icon="item.icon" :href="item.href" @click="close(false)">{{ item.label }}</UiMenuItem>
      <UiMenuDivider />
      <UiMenuItem icon="keyboard" keys="?" @click="close(); shortcuts = true">{{ t('shortcuts.title') }}</UiMenuItem>
      <UiMenuItem v-if="news.length" icon="sparkle" data-whats-new @click="close(); showNews()">{{ t('shell.help.whatsNew') }}<template v-if="unread" #end><UiChip tone="info">{{ t('shell.help.whatsNewCount', { n: formatNumber(unread, locale) }) }}</UiChip></template></UiMenuItem>
      <UiMenuItem v-if="statusHref" icon="activity" :href="statusHref" @click="close(false)">{{ t('shell.help.status') }}<template v-if="overall" #end><UiChip :tone="STATUS_CHIP[overall]">{{ t(`shell.help.states.${overall}`) }}</UiChip><span class="sr-only">{{ t('ui.newTab') }}</span></template></UiMenuItem>
      <UiMenuDivider />
      <UiMenuItem icon="mail" :to="support" @click="close(false)">{{ t('support.contact') }}</UiMenuItem>
      <p v-if="version" class="px-2.5 pt-1.5 pb-1 text-caption text-muted">{{ t('shell.help.version', { version }) }}</p>
    </template>
  </UiMenu>
</template>
