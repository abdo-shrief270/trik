<script setup lang="ts">
import type { Team } from '~/composables/useTeams'
import type { Conversation } from '../composables/useInbox'
import type { BulkBody, InboxTag } from '../composables/useInboxTools'
import { WINDOW_FROM, heldRows, scrollToRow, windowRange } from '../utils/list'
import { isOrderFilter } from '../utils/orders'
import type { InboxCounts } from '../composables/useInboxCounts'
import { INBOX_CHANNELS, narrowingCount, type InboxChannel, type InboxQueue, type InboxViewState } from '../utils/tools'

type NumberMark = { label?: string | null; display_phone_number?: string | null; external_id?: string; color?: string | null; test?: boolean }

/**
 * The conversations column (W1): the queue's name and the filter button, the search, what narrows the list, the bulk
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
  applied: { id: string; label: string }[]
  members: { user_id?: string; name?: string }[]
  nameOf: (id?: string | null) => string | null
  teamNameOf: (id?: string | null) => string | null
  numberOf: (id?: string | null) => NumberMark | null | undefined
  tags: InboxTag[]
  teams: Team[]
  channels: InboxChannel[]
  /** The order filters this person may use, with their counts (empty: they can't see orders). */
  orders: { id: string; label: string; count?: number }[]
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
  drop: [string]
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
const filtersOpen = defineModel<boolean>('filtersOpen', { default: false })
const { t, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const md = useBreakpoint('md')
const desk = useMediaQuery(FRAME_QUERY.desk)

const narrowing = computed(() => narrowingCount(props.state))
const title = computed(() => (props.state.assignee && props.state.queue === 'open' ? props.nameOf(props.state.assignee) ?? t('inbox.filters.open') : t(`inbox.filters.${props.state.queue}`)))
const countOf = (id: InboxQueue) => (id === 'closed' ? 0 : props.counts?.queues[id] ?? (id === 'mentions' ? props.mentionCount : id === 'mine' ? session.workspace?.badges?.assigned_to_me ?? 0 : 0))
// A phone's chips: the queues, and the two order groups that lose money first (W1-M); every other one is in the filters.
const quick = computed(() => props.orders.filter((o) => o.id === 'high_risk' || o.id === 'awaiting_deposit'))
const queues = computed(() => {
  const queue = (id: InboxQueue) => ({ id: id as string, label: t(`inbox.filters.${id}`), count: countOf(id) || undefined })
  return [queue('mine'), queue('unassigned'), ...quick.value.map((o) => ({ ...o, id: `order:${o.id}`, count: o.count || undefined })), queue('open'), queue('mentions'), queue('snoozed'), queue('closed')]
})
const queueChip = computed({
  get: () => (props.state.queue === 'open' && quick.value.some((o) => o.id === props.state.order) ? `order:${props.state.order}` : props.state.queue as string),
  set: (v: string | string[] | undefined) => {
    if (typeof v !== 'string' || v === queueChip.value) return
    const order = v.startsWith('order:') ? v.slice(6) : null
    if (order) emit('change', { queue: 'open', order: isOrderFilter(order) ? order : null, assignee: null })
    else emit('change', { queue: v as InboxQueue, ...(queueChip.value.startsWith('order:') ? { order: null } : {}) })
  },
})
/** The number beside the title: the queue's own, while nothing narrows it. */
const titleCount = computed(() => (props.state.queue === 'closed' || narrowing.value || !props.counts ? null : countOf(props.state.queue)))

// The chips under the search (W1): the channel, the customer's order, the sort. Each opens its choices.
const channelNow = computed(() => (props.state.channel ?? []).map((c) => t(`inbox.channel.${c}`)).join(locale.value === 'ar' ? '، ' : ', '))
const channelChoices = computed(() => INBOX_CHANNELS.filter((c) => c === 'whatsapp' || props.channels.includes(c)))
const orderNow = computed(() => props.orders.find((o) => o.id === props.state.order)?.label)
/** What is shown removable above the rows: the chips say the rest (a channel turned off here has no chip, yet an old address may name it). */
const others = computed(() => props.applied.filter((a) => a.id === 'channel' ? channelChoices.value.length < 2 : a.id === 'order' ? !props.orders.length : a.id !== 'sort'))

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
    <!-- A phone: the page's title, mentions and filters, the search, then the queues as chips (W1-M) -->
    <header v-if="!md" class="shrink-0 px-4 pt-3 pb-2">
      <div class="flex min-h-11 items-center justify-between gap-2">
        <component :is="headingTag" tabindex="-1" data-view-focus="list" class="font-display text-h1 font-bold outline-none">{{ t('nav.inbox') }}</component>
        <div class="flex items-center gap-1">
          <UiButton v-if="comments" variant="ghost" icon="note" to="/inbox/comments" :label="t('inbox.side.comments')" data-comments-link />
          <UiButton v-if="canReply" variant="ghost" icon="checkCircle" data-select-toggle :aria-pressed="selecting" :label="t('inbox.bulk.select')" @click="selecting = !selecting" />
          <UiButton variant="ghost" class="relative" data-mentions aria-haspopup="dialog" :aria-label="newsCount ? `${t('notify.title')}, ${t('shell.unreadCount', { n: formatNumber(newsCount, locale) })}` : t('notify.title')" @click="emit('mentions')">
            <UiIcon name="bell" :size="20" /><UiBadge v-if="newsCount" class="absolute -end-0.5 -top-0.5" tone="alert" :count="newsCount" aria-hidden="true" />
          </UiButton>
          <UiButton variant="ghost" class="relative" aria-haspopup="dialog" data-inbox-filters :aria-label="narrowing ? t('shell.filters.on', { n: formatNumber(narrowing, locale) }) : t('shell.filters.button')" @click="filtersOpen = true">
            <UiIcon name="filter" :size="20" /><UiBadge v-if="narrowing" class="absolute -end-0.5 -top-0.5" tone="indigo" :count="narrowing" aria-hidden="true" />
          </UiButton>
        </div>
      </div>
      <UiSearchField v-model="search" data-inbox-search class="mt-1" :debounce="350" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" :hint="searchHint" @search="emit('search', $event)" />
      <UiFilterChips v-model="queueChip" class="mt-2.5" :label="t('inbox.queue')" :chips="queues" />
      <UiFilterChips v-if="applied.length" class="mt-2" removable clearable wrap :label="t('inbox.views.applied')" :chips="applied" @remove="emit('drop', $event)" @clear="emit('clearFilters')" />
    </header>

    <!-- From 768 px: the queue's name with "tick all" and the filter button, the search, what narrows the list -->
    <header v-else class="relative shrink-0 px-3.5 pt-2.5 pb-2.5">
      <div class="flex h-9 items-center gap-2">
        <UiButton v-if="!desk" icon="sidebar" variant="ghost" size="sm" aria-haspopup="dialog" :label="t('inbox.side.open')" data-inbox-side-open @click="emit('side')" />
        <label v-if="canReply" class="relative flex shrink-0 cursor-pointer items-center hit-44">
          <input type="checkbox" class="size-4 accent-indigo" :checked="allPicked" :indeterminate="picked.length > 0 && !allPicked" :aria-label="t('inbox.bulk.selectAll')" data-select-all @change="toggleAll">
        </label>
        <component :is="headingTag" tabindex="-1" data-view-focus="list" class="min-w-0 truncate text-title font-semibold outline-none">{{ title }}</component>
        <span v-if="titleCount !== null" class="text-caption text-muted tabular-nums" data-queue-count>{{ formatNumber(titleCount, locale) }}</span>
        <span class="ms-auto flex items-center gap-0.5">
          <UiButton v-if="canReply" icon="checkCircle" variant="ghost" size="sm" data-select-toggle :aria-pressed="selecting" :label="t('inbox.bulk.select')" @click="selecting = !selecting" />
          <UiButton variant="ghost" size="sm" class="relative" aria-haspopup="dialog" :aria-expanded="filtersOpen" data-inbox-filters :aria-label="narrowing ? t('shell.filters.on', { n: formatNumber(narrowing, locale) }) : t('shell.filters.button')" @click="filtersOpen = !filtersOpen">
            <UiIcon name="sliders" :size="16" /><UiBadge v-if="narrowing" class="absolute -end-1 -top-1" tone="indigo" :count="narrowing" aria-hidden="true" />
          </UiButton>
        </span>
      </div>
      <UiSearchField v-model="search" data-inbox-search class="mt-1.5" :debounce="350" :label="t('inbox.search.label')" :placeholder="t('inbox.search.placeholder')" :hint="searchHint" @search="emit('search', $event)" />
      <div class="mt-2 flex flex-wrap gap-1.5" data-list-chips>
        <UiMenu v-if="channelChoices.length > 1" :label="t('inbox.narrow.channel')" width="w-52">
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="channelNow || t('inbox.channel.all')" :active="!!channelNow" v-bind="attrs" @click="toggle" @clear="emit('change', { channel: [] })" /></template>
          <template #default="{ close }">
            <UiMenuItem :checked="!channelNow" @click="emit('change', { channel: [] }); close()">{{ t('inbox.channel.all') }}</UiMenuItem>
            <UiMenuItem v-for="c in channelChoices" :key="c" :checked="state.channel?.length === 1 && state.channel[0] === c" @click="emit('change', { channel: [c] }); close()">
              <template #icon><ChannelIcon :channel="c" :size="15" /></template>{{ t(`inbox.channel.${c}`) }}
            </UiMenuItem>
          </template>
        </UiMenu>
        <UiMenu v-if="orders.length" :label="t('inbox.byOrder.filter')" width="w-60" data-order-filter>
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="orderNow ?? t('inbox.byOrder.label')" :active="!!orderNow" v-bind="attrs" @click="toggle" @clear="emit('change', { order: null })" /></template>
          <template #default="{ close }">
            <UiMenuItem :checked="!state.order" @click="emit('change', { order: null }); close()">{{ t('inbox.byOrder.all') }}</UiMenuItem>
            <UiMenuItem v-for="o in orders" :key="o.id" :checked="state.order === o.id" @click="emit('change', { order: isOrderFilter(o.id) ? o.id : null }); close()">
              {{ o.label }}<template v-if="o.count !== undefined && state.order !== o.id" #end><span class="text-caption text-muted tabular-nums">{{ formatNumber(o.count, locale) }}</span></template>
            </UiMenuItem>
          </template>
        </UiMenu>
        <UiMenu :label="t('inbox.sort.label')" width="w-52" data-sort>
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t(`inbox.sort.${state.sort ?? 'newest'}`)" :active="!!state.sort" :clearable="false" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close }">
            <UiMenuItem v-for="s in (['newest', 'oldest_waiting'] as const)" :key="s" :checked="(state.sort ?? 'newest') === s" @click="emit('change', { sort: s === 'newest' ? null : s }); close()">{{ t(`inbox.sort.${s}`) }}</UiMenuItem>
          </template>
        </UiMenu>
      </div>
      <UiFilterChips v-if="others.length" class="mt-2" removable clearable wrap :label="t('inbox.views.applied')" :chips="others" @remove="emit('drop', $event)" @clear="emit('clearFilters')" />
      <slot name="filters" />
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

    <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto border-t border-line" @scroll.passive="onScroll" @focusin="onFocusIn" @pointerenter="hold" @pointerleave="release">
      <UiSkeletonRows v-if="loading && !loaded" shape="list" :rows="7" />
      <UiErrorState v-else-if="error" compact :message="explain(error)" :request-id="error.problem.requestId" :retrying="loading" @retry="emit('reload')" />
      <template v-else-if="!loaded">
        <UiEmptyState v-if="searched" compact variant="filtered" :title="t('inbox.search.none')" :body="t('inbox.search.noneApi')">
          <UiButton variant="secondary" size="sm" @click="emit('clearSearch')">{{ t('inbox.search.clear') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else-if="state.sort && narrowing === 1" variant="done" :title="t('inbox.sort.empty.title')" :body="t('inbox.sort.empty.body')">
          <UiButton variant="secondary" size="sm" @click="emit('change', { sort: null })">{{ t('inbox.sort.newest') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else-if="narrowing" variant="filtered" :title="t('inbox.views.emptyFiltered.title')" :body="t('inbox.views.emptyFiltered.body')">
          <UiButton variant="secondary" size="sm" @click="emit('clearFilters')">{{ t('ui.filters.clear') }}</UiButton>
        </UiEmptyState>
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
