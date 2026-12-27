<script setup lang="ts">
import type { Team } from '~/composables/useTeams'
import type { Conversation } from '../composables/useInbox'
import type { BulkBody, InboxTag } from '../composables/useInboxTools'
import { WINDOW_FROM, heldRows, scrollToRow, windowRange } from '../utils/list'
import type { InboxCounts } from '../composables/useInboxCounts'
import { INBOX_QUEUES, type InboxQueue, type InboxViewState } from '../utils/tools'

type NumberMark = { label?: string | null; display_phone_number?: string | null; external_id?: string; color?: string | null; test?: boolean }

/**
 * The conversations column (W1): the queue's name (on a phone: tabs of queues and saved views), the search, what narrows the list, the bulk
 * bar, then the rows. It is its own component so typing a reply never redraws it.
 *
 * - Long lists draw only the rows near the viewport (every row has the same height); short ones draw all rows and
 *   glide (UiListMotion).
 * - While a mouse pointer is on the list nothing under it moves: new and reordered rows wait, and a quiet button says
 *   how many (`heldRows`).
 * - The next page loads by itself near the end; the button under the rows does the same for a keyboard.
 */
const props = defineProps<{
  state: InboxViewState
  /** The rows to show (already narrowed by the search box). */
  items: Conversation[]
  /** Rows loaded from the API (before the search box narrows them). */
  loaded: number
  loading: boolean
  error: ApiError | null
  hasMore: boolean
  /** The next page did not arrive (the rows stay; the button asks again). */
  moreFailed?: boolean
  /** The API's answer for what is in the search box is on screen. */
  searched: boolean
  searchHint?: string
  highlight: string | null
  selected: string | null
  picked: string[]
  busyBulk: boolean
  /** What narrows the queue: a chip for each. */
  applied: AppliedFilter[]
  /** A phone's daily shortcuts, beside what is on. */
  shortcuts: (AppliedFilter & { count?: number | string })[]
  /** The same with what is searched for: what an empty list names. */
  narrowing: AppliedFilter[]
  /** What comes back without one of them, in words, by its id. */
  leaves: Record<string, string>
  /** How many conversations the list has, when that is known. */
  size: { n: number; more: boolean } | null
  /** The same in words ("4 conversations"), for the row under a phone's chips. */
  total: string
  /** Whose saved view this is, when the team shares it. */
  note?: string
  views: ListView[]
  /** A phone's tab: a queue, or a saved view's id. */
  tab: string
  members: { user_id?: string; name?: string }[]
  nameOf: (id?: string | null) => string | null
  teamNameOf: (id?: string | null) => string | null
  numberOf: (id?: string | null) => NumberMark | null | undefined
  tags: InboxTag[]
  teams: Team[]
  /** The side panel's numbers (null before the first answer). */
  counts?: InboxCounts | null
  timeZone: string
  /** Unread mentions (the Mentions queue's count). */
  mentionCount: number
  /** Unread notifications (the phone's bell). */
  newsCount: number
  /** The comments inbox is on for this person (the side panel links to it; a phone has no side panel). */
  comments?: boolean
  canReply: boolean
  canAssignOthers: boolean
  canManageTags: boolean
  /** The page's `h1` is this column's title (a phone showing the list, or any wider screen). */
  headingTag: 'h1' | 'h2'
  explain: (e: unknown) => string
}>()
const emit = defineEmits<{
  search: [string]
  change: [Partial<InboxViewState>]
  tab: [string]
  /** A shortcut, by its chip's id. */
  press: [string]
  drop: [string]
  /** Open the phone's filters. */
  filters: []
  clearFilters: []
  clearSearch: []
  reload: []
  more: []
  /** `ids`: the rows as they are on screen (for Shift+click). */
  toggle: [id: string, shift: boolean, ids: string[]]
  all: []
  bulk: [Omit<BulkBody, 'conversation_ids'>]
  tagsCreated: []
  side: []
  mentions: []
}>()
const search = defineModel<string>('search', { default: '' })
const selecting = defineModel<boolean>('selecting', { default: false })
const { t, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const md = useBreakpoint('md')
const desk = useMediaQuery(FRAME_QUERY.desk)

const title = computed(() => t(`inbox.filters.${props.state.queue}`))
const countOf = (id: InboxQueue) => (id === 'closed' ? 0 : props.counts?.queues[id] ?? (id === 'mentions' ? props.mentionCount : id === 'mine' ? session.workspace?.badges?.assigned_to_me ?? 0 : 0))
const tabs = computed(() => [...INBOX_QUEUES.map((id) => ({ id: id as string, label: t(`inbox.filters.${id}`), count: countOf(id) ? capped(countOf(id)) : undefined })), ...props.views.filter((v) => v.usable).map((v) => ({ id: v.id, label: v.name, icon: 'star' as const }))])
const tabModel = computed({ get: () => props.tab, set: (id: string | undefined) => id && emit('tab', id) })
const TABS = 'inbox-queue'
/** The number beside the title: the queue's own, or the list's while a filter or a search narrows it. */
const titleCount = computed(() => {
  if (props.state.queue === 'closed' || props.applied.length || props.highlight) return props.size ? capped(props.size.n, props.size.more) : null
  return props.counts ? capped(countOf(props.state.queue)) : null
})
/** Wider than a phone the sort has its own menu above the rows. */
const chips = computed(() => props.applied.filter((a) => filterOf(a.id).field !== 'sort'))

// ---- nothing moves under a mouse pointer
const held = ref<Conversation[] | null>(null)
const view = computed(() => (held.value ? heldRows(held.value, props.items) : { rows: props.items, waiting: 0 }))
const rows = computed(() => view.value.rows)
function hold(e: PointerEvent) {
  if (e.pointerType === 'mouse' && !held.value && props.items.length) held.value = props.items
}
function release() {
  held.value = null
}
// another queue, filter or search: a different list, not an update of this one
// (the same when the list starts over: another workspace, "Try again")
watch(() => [JSON.stringify(props.state), props.highlight, props.loaded === 0], release)

// ---- only the rows near the viewport are drawn in a long list
const scroller = ref<HTMLElement | null>(null)
const top = ref(0)
const height = ref(600)
const rowHeight = ref(92)
const width = ref(0)
function measure() {
  const el = scroller.value
  if (!el) return
  height.value = el.clientHeight
  width.value = el.clientWidth
  const row = el.querySelector<HTMLElement>('[data-conversation-row]')
  if (row?.offsetHeight) rowHeight.value = row.offsetHeight
}
const windowed = computed(() => rows.value.length > WINDOW_FROM)
const range = computed(() => (windowed.value ? windowRange(top.value, height.value, rowHeight.value, rows.value.length) : { start: 0, end: rows.value.length, before: 0, after: 0 }))
const drawn = computed(() => rows.value.slice(range.value.start, range.value.end))
let observer: ResizeObserver | undefined
onMounted(() => {
  measure()
  if (scroller.value && typeof ResizeObserver === 'function') {
    observer = new ResizeObserver(measure)
    observer.observe(scroller.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())
watch(() => rows.value.length, () => nextTick(measure))
function onScroll() {
  const el = scroller.value
  if (!el) return
  top.value = el.scrollTop
  if (props.hasMore && !props.loading && !props.moreFailed && el.scrollHeight - el.scrollTop - el.clientHeight < rowHeight.value * 6) emit('more')
}

/** Where the keyboard was: its row is not always in the page (scrolled out of a long list, or the list just became one). */
let cursor: string | null = null
function onFocusIn(e: FocusEvent) {
  cursor = (e.target as HTMLElement | null)?.dataset?.conversation ?? cursor
}
watch(() => props.selected, (id) => (cursor = id ?? cursor))

/** Keyboard J / K: focus the next or previous conversation, drawing it first when it is outside the window. */
async function move(delta: 1 | -1) {
  const list = rows.value
  if (!list.length) return false
  const active = document.activeElement as HTMLElement | null
  const focused = active?.dataset?.conversation ?? (!active || active === document.body ? cursor : null)
  let at = list.findIndex((c) => c.id === focused)
  if (at === -1) at = list.findIndex((c) => c.id === props.selected)
  const index = moveIndex(at, list.length, delta)
  const target = list[index]
  const el = scroller.value
  if (!target || !el) return false
  if (windowed.value) {
    el.scrollTop = scrollToRow(index, el.scrollTop, el.clientHeight, rowHeight.value)
    top.value = el.scrollTop
    await nextTick()
  }
  const link = el.querySelector<HTMLElement>(`[data-conversation="${CSS.escape(target.id ?? '')}"]`)
  link?.focus()
  link?.scrollIntoView({ block: 'nearest' })
}
function focusSearch() {
  const box = scroller.value?.parentElement?.querySelector<HTMLElement>('[data-inbox-search] input')
  if (!box || !box.offsetParent) return false as const
  box.focus()
}
/** The tick box in the header: everything loaded, or nothing. */
const allPicked = computed(() => props.picked.length > 0 && props.picked.length >= Math.min(props.items.length, 100))
function toggleAll() {
  if (allPicked.value) selecting.value = false
  else {
    selecting.value = true
    emit('all')
  }
}
defineExpose({ move, focusSearch })
</script>

<template>
  <section class="relative flex min-h-0 w-full shrink-0 flex-col border-line bg-surface md:w-[300px] md:border-e desk:w-80" :aria-label="t('inbox.conversations')" data-inbox-list>
    <!-- A phone: the page's title, mentions, the queues and saved views as tabs, the search, then the filters (W1-M) -->
    <header v-if="!md" class="shrink-0 px-4 pt-3 pb-2.5">
      <div class="flex min-h-11 items-center justify-between gap-2">
        <component :is="headingTag" tabindex="-1" data-view-focus="list" class="font-display text-h1 font-bold outline-none">{{ t('nav.inbox') }}</component>
        <div class="flex items-center gap-1">
          <UiButton v-if="comments" variant="ghost" icon="note" to="/inbox/comments" :label="t('inbox.side.comments')" data-comments-link />
          <UiButton v-if="canReply" variant="ghost" icon="checkCircle" data-select-toggle :aria-pressed="selecting" :label="t('inbox.bulk.select')" @click="selecting = !selecting" />
          <UiButton variant="ghost" class="relative" data-mentions aria-haspopup="dialog" :aria-label="newsCount ? `${t('notify.title')}, ${t('shell.unreadCount', { n: formatNumber(newsCount, locale) })}` : t('notify.title')" @click="emit('mentions')">
            <UiIcon name="bell" :size="20" /><UiBadge v-if="newsCount" class="absolute -end-0.5 -top-0.5" tone="alert" :count="newsCount" aria-hidden="true" />
          </UiButton>
        </div>
      </div>
      <UiTabs :id="TABS" v-model="tabModel" class="-mx-4 px-4" :label="t('inbox.queue')" :tabs="tabs" data-inbox-tabs />
      <UiSearchField v-model="search" data-inbox-search class="mt-3" :debounce="350" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" :hint="searchHint" @search="emit('search', $event)" />
      <UiFilterBar class="mt-2.5" button :applied="applied" :shortcuts="shortcuts" :total="total" :note="note" @open="emit('filters')" @remove="emit('drop', $event)" @press="emit('press', $event)" @clear="emit('clearFilters')" />
    </header>

    <!-- From 768 px: the queue's name with "tick all", the search, the sort and what narrows the list (the filters are in the side panel) -->
    <header v-else class="relative shrink-0 px-3.5 pt-2.5 pb-2.5">
      <div class="flex h-9 items-center gap-2">
        <UiButton v-if="!desk" variant="ghost" size="sm" class="relative" aria-haspopup="dialog" :aria-label="applied.length ? `${t('inbox.side.open')}, ${t('shell.filters.on', { n: formatNumber(applied.length, locale) })}` : t('inbox.side.open')" data-inbox-side-open data-inbox-filters @click="emit('side')">
          <UiIcon name="sidebar" :size="16" /><UiBadge v-if="applied.length" class="absolute -end-1 -top-1" tone="indigo" :count="applied.length" aria-hidden="true" />
        </UiButton>
        <label v-if="canReply" class="relative flex shrink-0 cursor-pointer items-center hit-44">
          <input type="checkbox" class="size-4 accent-indigo" :checked="allPicked" :indeterminate="picked.length > 0 && !allPicked" :aria-label="t('inbox.bulk.selectAll')" data-select-all @change="toggleAll">
        </label>
        <component :is="headingTag" tabindex="-1" data-view-focus="list" class="min-w-0 truncate text-title font-semibold outline-none">{{ title }}</component>
        <span v-if="titleCount !== null" class="text-caption text-muted tabular-nums" data-queue-count>{{ countText(titleCount, locale) }}</span>
        <span class="ms-auto flex items-center gap-0.5">
          <UiButton v-if="canReply" icon="checkCircle" variant="ghost" size="sm" data-select-toggle :aria-pressed="selecting" :label="t('inbox.bulk.select')" @click="selecting = !selecting" />
        </span>
      </div>
      <UiSearchField v-model="search" data-inbox-search class="mt-1.5" :debounce="350" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" :hint="searchHint" @search="emit('search', $event)" />
      <UiFilterBar class="mt-2" :applied="chips" @remove="emit('drop', $event)" @clear="emit('clearFilters')">
        <UiMenu :label="t('inbox.sort.label')" width="w-52" data-sort>
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t(`inbox.sort.${state.sort ?? 'newest'}`)" :active="!!state.sort" :clearable="false" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close }">
            <UiMenuItem v-for="s in (['newest', 'oldest_waiting'] as const)" :key="s" :checked="(state.sort ?? 'newest') === s" @click="emit('change', { sort: s === 'newest' ? null : s }); close()">{{ t(`inbox.sort.${s}`) }}</UiMenuItem>
          </template>
        </UiMenu>
      </UiFilterBar>
    </header>

    <InboxBulkBar
      v-if="selecting"
      :count="picked.length"
      :loaded="items.length"
      :queue="state.queue"
      :members="members"
      :can-assign-others="canAssignOthers"
      :tags="tags"
      :teams="teams"
      :can-manage-tags="canManageTags"
      :time-zone="timeZone"
      :busy="busyBulk"
      @act="emit('bulk', $event)"
      @all="emit('all')"
      @clear="selecting = false"
      @tags-created="emit('tagsCreated')"
    />

    <button v-if="view.waiting" type="button" class="shrink-0 border-y border-line bg-surface-selected px-3.5 py-1.5 text-start text-caption font-medium text-indigo hover:underline" data-list-waiting @click="release">
      {{ t('inbox.list.waiting', { n: formatNumber(view.waiting, locale) }, view.waiting) }}
    </button>

    <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto border-t border-line" v-bind="md ? {} : { 'id': tabPanelId(TABS, tab), 'role': 'tabpanel', 'aria-labelledby': tabDomId(TABS, tab) }" @scroll.passive="onScroll" @focusin="onFocusIn" @pointerenter="hold" @pointerleave="release">
      <UiSkeletonRows v-if="loading && !loaded" shape="list" :rows="7" />
      <UiErrorState v-else-if="error" compact :message="explain(error)" :request-id="error.problem.requestId" :retrying="loading" @retry="emit('reload')" />
      <template v-else-if="!loaded">
        <UiEmptyState v-if="searched && !applied.length" compact variant="filtered" :title="t('inbox.search.none')" :body="t('inbox.search.noneApi')">
          <UiButton variant="secondary" size="sm" @click="emit('clearSearch')">{{ t('inbox.search.clear') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else-if="state.sort && applied.length === 1 && !searched" variant="done" :title="t('inbox.sort.empty.title')" :body="t('inbox.sort.empty.body')">
          <UiButton variant="secondary" size="sm" @click="emit('change', { sort: null })">{{ t('inbox.sort.newest') }}</UiButton>
        </UiEmptyState>
        <UiFilterNone v-else-if="applied.length" :title="t('inbox.views.emptyFiltered.title')" :applied="narrowing" :leaves="leaves" @remove="emit('drop', $event)" @clear="emit('clearFilters'); searched && emit('clearSearch')" />
        <UiEmptyState
          v-else-if="state.queue === 'open'"
          variant="first-run"
          icon="inbox"
          :title="t('inbox.empty.open.title')"
          :body="t('inbox.empty.open.body')"
          :steps="[t('inbox.empty.open.step1'), t('inbox.empty.open.step2')]"
          :learn-more-href="helpUrl('inbox', locale)"
          :learn-more-label="t('inbox.empty.open.guide')"
        >
          <SetupHint :needs="['whatsapp']" />
        </UiEmptyState>
        <UiEmptyState v-else :variant="state.queue === 'closed' || state.queue === 'snoozed' || state.queue === 'mentions' ? 'default' : 'done'" :icon="state.queue === 'mentions' ? 'bell' : state.queue === 'snoozed' ? 'clock' : undefined" :title="t(`inbox.empty.${state.queue}.title`)" :body="t(`inbox.empty.${state.queue}.body`)" />
      </template>
      <UiEmptyState v-else-if="!rows.length" compact variant="filtered" :title="t('inbox.search.none')" :body="t(hasMore ? 'inbox.search.noneMore' : 'inbox.search.noneAll')">
        <UiButton variant="secondary" size="sm" @click="emit('clearSearch')">{{ t('inbox.search.clear') }}</UiButton>
      </UiEmptyState>
      <template v-else>
        <!-- a long list: the rows near the viewport, between two spacers that keep the scrollbar true -->
        <ul v-if="windowed" :style="{ paddingTop: `${range.before}px`, paddingBottom: `${range.after}px` }" data-windowed>
          <li v-for="c in drawn" :key="c.id">
            <ConversationItem
              :conversation="c"
              :active="c.id === selected"
              :assignee-name="nameOf(c.assignee_id)"
              :team-name="teamNameOf(c.team_id)"
              :number="numberOf(c.number_id)"
              :highlight="highlight"
              :selecting="selecting"
              :selected="picked.includes(c.id as string)"
              :time-zone="timeZone"
              :query="route.query"
              :line="width"
              @toggle="emit('toggle', c.id as string, $event, rows.map((r) => r.id as string))"
            />
          </li>
        </ul>
        <UiListMotion v-else tag="ul" :keys="rows.map((c) => c.id as string)">
          <li v-for="c in rows" :key="c.id">
            <ConversationItem
              :conversation="c"
              :active="c.id === selected"
              :assignee-name="nameOf(c.assignee_id)"
              :team-name="teamNameOf(c.team_id)"
              :number="numberOf(c.number_id)"
              :highlight="highlight"
              :selecting="selecting"
              :selected="picked.includes(c.id as string)"
              :time-zone="timeZone"
              :query="route.query"
              :line="width"
              @toggle="emit('toggle', c.id as string, $event, rows.map((r) => r.id as string))"
            />
          </li>
        </UiListMotion>
        <div class="px-3.5 py-3">
          <p v-if="moreFailed" role="status" class="mb-2 text-caption text-danger">{{ t('inbox.list.moreFailed') }}</p>
          <UiPagination :loaded="loaded" :has-more="hasMore" :loading="loading" @load-more="emit('more')" />
        </div>
      </template>
    </div>
  </section>
</template>
