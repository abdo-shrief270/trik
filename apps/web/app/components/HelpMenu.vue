<script setup lang="ts">
/**
 * Help: the guide for the page you are on, getting started, all guides (on the marketing site, in a new tab) and
 * Trik support. `variant`: `rail` (an entry of the desktop rail), `icon` (the phone top bar) open a menu; `list`
 * renders the same links as rows (the phone "More" sheet).
 *
 * Guide links come from `helpUrl()` (app/utils/help.ts): add a topic there, not a URL here.
 */
const props = withDefaults(defineProps<{ variant?: 'rail' | 'icon' | 'list'; wide?: boolean }>(), { variant: 'rail', wide: false })
const route = useRoute()
const { t, locale } = useI18n()

const pageTopic = computed(() => helpTopicForPath(route.path))
const items = computed(() => [
  ...(pageTopic.value && pageTopic.value !== 'getting-started' ? [{ id: 'page', icon: 'book' as const, label: t('shell.help.page'), href: helpUrl(pageTopic.value, locale.value) }] : []),
  { id: 'start', icon: 'checkCircle' as const, label: t('shell.help.start'), href: helpUrl('getting-started', locale.value) },
  { id: 'all', icon: 'help' as const, label: t('shell.help.all'), href: helpUrl('index', locale.value) },
])
// Support remembers where the user came from (the ticket carries the page they were on).
const support = computed(() => ({ path: '/support', query: route.path.startsWith('/support') ? {} : { from: route.path } }))
const shortcuts = useShortcutsSheet()
const row = 'flex w-full items-center gap-3 rounded-control px-3 py-2 text-start hover:bg-paper focus:bg-paper'
</script>

<template>
  <ul v-if="props.variant === 'list'">
    <li v-for="item in items" :key="item.id">
      <a :href="item.href" target="_blank" rel="noopener" :class="row" class="min-h-12">
        <UiIcon :name="item.icon" :size="20" class="text-muted" /><span class="flex-1">{{ item.label }}</span>
        <UiIcon name="externalLink" :size="16" class="text-muted" /><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
    </li>
    <li>
      <NuxtLink :to="support" :class="row" class="min-h-12">
        <UiIcon name="mail" :size="20" class="text-muted" /><span class="flex-1">{{ t('support.contact') }}</span>
        <UiIcon name="chevronRight" :size="16" class="text-muted" />
      </NuxtLink>
    </li>
  </ul>

  <UiMenu v-else :label="t('nav.help')" :placement="props.variant === 'rail' ? 'side-up' : 'end'" width="w-64">
    <template #trigger="{ toggle, attrs }">
      <button
        v-if="props.variant === 'icon'"
        type="button"
        v-bind="attrs"
        class="grid size-11 place-items-center rounded-control text-mist hover:bg-white/6 hover:text-white"
        :aria-label="t('nav.help')"
        @click="toggle"
      >
        <UiIcon name="help" :size="22" />
      </button>
      <AppRailItem v-else v-bind="attrs" icon="help" :label="t('nav.help')" :wide="props.wide" @click="toggle" />
    </template>
    <template #default="{ close }">
      <a v-for="item in items" :key="item.id" :href="item.href" target="_blank" rel="noopener" role="menuitem" :class="row" class="min-h-11 focus:outline-none" @click="close(false)">
        <UiIcon :name="item.icon" :size="18" class="text-muted" /><span class="flex-1">{{ item.label }}</span>
        <UiIcon name="externalLink" :size="14" class="text-muted" /><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
      <button type="button" role="menuitem" :class="row" class="min-h-11 focus:outline-none" @click="close(); shortcuts = true">
        <UiIcon name="rules" :size="18" class="text-muted" /><span class="flex-1">{{ t('shortcuts.title') }}</span>
        <kbd class="rounded-md border border-line-strong bg-paper px-1.5 text-sm font-semibold text-muted" aria-hidden="true">?</kbd>
      </button>
      <NuxtLink :to="support" role="menuitem" :class="row" class="min-h-11 focus:outline-none" @click="close(false)">
        <UiIcon name="mail" :size="18" class="text-muted" />{{ t('support.contact') }}
      </NuxtLink>
    </template>
  </UiMenu>
</template>
