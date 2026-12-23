<script setup lang="ts">
import type { SideItem } from '../../layers/ui/components/UiSideGroup.vue'

/** The side panel of Trik support: your requests by state, and Help. `counts` are left out until the list has loaded. */
const props = defineProps<{ view: TicketView | null; counts: Record<TicketView, number> | null }>()
const { t, locale } = useI18n()
const shortcuts = useShortcutsSheet()
const { status } = useSiteLinks()
const ICONS = { all: 'chat', waiting: 'clock', open: 'mail', done: 'check' } as const
const requests = computed<SideItem[]>(() => TICKET_VIEWS.map((v) => ({
  key: v, label: t(`support.views.${v}`), icon: ICONS[v], count: props.counts?.[v] ?? null, active: props.view === v,
  tone: v === 'waiting' && props.counts?.waiting ? 'danger' : 'default', to: { path: '/support', query: v === 'all' ? {} : { view: v } },
})))
const guides = computed(() => [
  { id: 'page', icon: 'book' as const, label: t('shell.help.page'), href: helpUrl('get-support', locale.value) },
  { id: 'start', icon: 'checkCircle' as const, label: t('shell.help.start'), href: helpUrl('getting-started', locale.value) },
  { id: 'all', icon: 'help' as const, label: t('shell.help.all'), href: helpUrl('index', locale.value) },
  ...(status.value ? [{ id: 'status', icon: 'activity' as const, label: t('shell.help.status'), href: status.value }] : []),
])
const row = 'relative flex min-h-[31px] w-full items-center gap-2 rounded-control px-2 py-[5px] text-start transition-colors duration-fast hover:bg-surface-hover max-md:min-h-11'
</script>

<template>
  <UiSideGroup :title="t('support.requests')" :items="requests" collapsible />
  <section class="mt-3.5" aria-labelledby="support-help">
    <h2 id="support-help" class="px-2 pb-1 text-xs font-semibold text-muted">{{ t('support.help') }}</h2>
    <ul class="flex flex-col gap-px">
      <li v-for="g in guides" :key="g.id">
        <a :href="g.href" target="_blank" rel="noopener" :class="row"><UiIcon :name="g.icon" :size="15" /><span class="min-w-0 flex-1 truncate">{{ g.label }}</span><span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </li>
      <li><button type="button" :class="row" aria-haspopup="dialog" @click="shortcuts = true"><UiIcon name="keyboard" :size="15" /><span class="min-w-0 flex-1 truncate">{{ t('shortcuts.title') }}</span></button></li>
    </ul>
  </section>
</template>
