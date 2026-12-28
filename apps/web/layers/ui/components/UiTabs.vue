<script lang="ts">
export interface TabItem {
  id: string
  label: string
  count?: number | string
  icon?: IconName
  /** Link mode: where the tab goes. Give every tab a `to`, or none. */
  to?: string
}
</script>

<script setup lang="ts">
/**
 * Tabs in two modes, both scroll sideways with faded edges when they don't fit (phones, long Arabic labels).
 *
 * In-page tabs (ARIA tabs pattern: arrow keys move between tabs, mirrored in RTL; Home/End jump):
 *
 *   <UiTabs id="orders" v-model="tab" :label="t('x.sections')" :tabs="[{ id: 'open', label: t('x.open'), count: 3 }, …]" />
 *   <div :id="tabPanelId('orders', tab)" role="tabpanel" :aria-labelledby="tabDomId('orders', tab)" tabindex="0">…</div>
 *
 * `id` is the prefix of the tab and panel ids (`<id>-tab-<tab>`, `<id>-panel-<tab>`): give each tab set on a page
 * its own, and build the panel's ids with `tabPanelId()` / `tabDomId()`. Without `id` a unique one is generated
 * (then the panel cannot name its tab: fine for link tabs, not for in-page tabs). Without `v-model`, or while the
 * model names no tab, the first tab is selected, so the keyboard can always reach the tab list.
 *
 * Link tabs (a <nav> of links, `aria-current="page"` on the current one; each tab has its own URL):
 *
 *   <UiTabs :label="t('settings.title')" :tabs="[{ id: 'team', label: t('settings.team'), to: '/settings/team' }, …]" />
 *
 * In link mode the current tab is the one whose `to` matches the route (or is its parent path); pass `v-model`
 * to decide yourself.
 */
const props = defineProps<{ tabs: TabItem[]; label: string; id?: string }>()
const generated = useId()
const base = computed(() => props.id ?? generated)
const active = defineModel<string>()
const refs = ref<HTMLElement[]>([])
const scroller = ref<HTMLElement | null>(null)
const { edges } = useOverflowFade(scroller)
const route = useRoute()
const { locale } = useI18n()

const linkMode = computed(() => props.tabs.some((t) => t.to))
const current = computed(() => {
  if (!linkMode.value) return selectedTab(props.tabs, active.value)
  if (active.value !== undefined) return active.value
  // the longest matching `to`, so "/settings" does not win over "/settings/team"
  const hits = props.tabs.filter((t) => t.to && (route.path === t.to || route.path.startsWith(`${t.to}/`)))
  return hits.sort((a, b) => b.to!.length - a.to!.length)[0]?.id
})

function onKey(e: KeyboardEvent, i: number) {
  const to = rovingIndex(e.key, i, props.tabs.length, { rtl: document.documentElement.dir === 'rtl' })
  if (to < 0) return
  e.preventDefault()
  active.value = props.tabs[to]!.id
  refs.value[to]?.focus()
}

// keep the current tab in view when it changes (a deep link to the 7th settings tab on a phone); `scroll-px-9` stops it
// clear of the faded edge (28 px)
watch(current, async (id) => {
  await nextTick()
  const el = refs.value[props.tabs.findIndex((t) => t.id === id)]
  const target = el && '$el' in el ? (el.$el as HTMLElement) : el
  target?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
}, { immediate: true })

const tabClass = (on: boolean) => [
  'relative flex shrink-0 items-center gap-1.5 border-b-2 pt-2.5 pb-[9px] text-body font-medium whitespace-nowrap transition-colors duration-fast hit-44 focus-visible:-outline-offset-2',
  on ? 'border-indigo text-indigo' : 'border-transparent text-muted hover:text-ink',
]
</script>

<template>
  <div class="border-b border-line">
    <component
      :is="linkMode ? 'nav' : 'div'"
      ref="scroller"
      :role="linkMode ? undefined : 'tablist'"
      :aria-label="label"
      class="fade-edges -mb-px flex scroll-px-9 gap-5 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      :data-fade-left="edges.left || undefined"
      :data-fade-right="edges.right || undefined"
    >
      <template v-if="linkMode">
        <NuxtLink v-for="tab in tabs" :key="tab.id" ref="refs" :to="tab.to" :aria-current="current === tab.id ? 'page' : undefined" :class="tabClass(current === tab.id)">
          <UiIcon v-if="tab.icon" :name="tab.icon" :size="16" />
          {{ tab.label }}
          <span v-if="tab.count !== undefined" class="text-caption tabular-nums" :class="current === tab.id ? '' : 'text-muted'">{{ countText(tab.count, locale) }}</span>
        </NuxtLink>
      </template>
      <template v-else>
        <button
          v-for="(tab, i) in tabs"
          :id="tabDomId(base, tab.id)"
          :key="tab.id"
          ref="refs"
          type="button"
          role="tab"
          :aria-selected="current === tab.id"
          :aria-controls="tabPanelId(base, tab.id)"
          :tabindex="current === tab.id ? 0 : -1"
          :class="tabClass(current === tab.id)"
          @click="active = tab.id"
          @keydown="onKey($event, i)"
        >
          <UiIcon v-if="tab.icon" :name="tab.icon" :size="16" />
          {{ tab.label }}
          <span v-if="tab.count !== undefined" class="text-caption tabular-nums" :class="current === tab.id ? '' : 'text-muted'">{{ countText(tab.count, locale) }}</span>
        </button>
      </template>
    </component>
  </div>
</template>
