<script setup lang="ts">
import type { TableColumn } from '../../../layers/ui/components/UiTable.vue'

/**
 * Trik support (A9): your requests, and a new one beside them. On a phone the new request is its own screen
 * (`?new=1`, the first UiFrame below). The view is in the address, so Back returns to it. The list is the API's newest 50: searching and the
 * views work on those.
 */
const { t, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const { tickets, counts, problem, loading, refresh } = useTickets()
const phone = useMediaQuery('(max-width: 767px)')
useHead({ title: () => `${t('support.title')} · ${t('brand.name')}` })

const view = computed<TicketView>(() => (isTicketView(route.query.view) ? route.query.view : 'all'))
const search = ref('')
const rows = computed(() => filterTickets(tickets.value ?? [], view.value, search.value))
const filtered = computed(() => view.value !== 'all' || !!search.value.trim())
const waiting = useDelayedLoading(() => loading.value && !tickets.value)
// Where the person came from goes with the request. Only a path of this app, and only the path: a search is theirs.
const from = computed(() => (typeof route.query.from === 'string' && /^\/(?!\/)/.test(route.query.from) ? route.query.from.split('?')[0]!.slice(0, 200) : null))
const writing = computed(() => route.query.new === '1')
const newLink = computed(() => ({ path: '/support', query: { ...route.query, new: '1' } }))
const listLink = computed(() => ({ path: '/support', query: { ...route.query, new: undefined } }))
const asideOpen = ref(false)
// a link to the form (?new=1) on a tablet opens the folded panel
onMounted(() => { if (writing.value) asideOpen.value = true })

const workspaceName = (id: string | null) => session.workspaces.find((w) => w.id === id)?.name ?? null
const several = computed(() => new Set((tickets.value ?? []).map((tk) => tk.workspace_id)).size > 1)
const columns = computed<TableColumn[]>(() => [
  { id: 'subject', label: t('support.cols.request'), primary: true },
  { id: 'number', label: t('support.cols.number') },
  { id: 'status', label: t('support.cols.status') },
  { id: 'updated', label: t('support.cols.updated'), class: 'whitespace-nowrap' },
])
const summary = computed(() => {
  const n = tickets.value?.length ?? 0
  return n >= TICKETS_MAX ? t('support.countCapped', { n: formatNumber(n, locale.value) }) : t('support.count', { n: formatNumber(n, locale.value) }, n)
})
</script>

<template>
  <UiFrame v-if="phone && writing">
    <template #topbar>
      <UiButton :to="listLink" icon="arrowStart" :label="t('support.back')" variant="ghost" class="-ms-2" />
      <h1 class="font-display text-h2 font-bold">{{ t('support.newTitle') }}</h1>
    </template>
    <div class="px-gutter py-4"><SupportNew :from="from" /></div>
  </UiFrame>

  <UiFrame v-else v-model:aside-open="asideOpen" :title="t('support.title')" :side-label="t('support.requests')" :aside-label="t('support.newTitle')">
    <template #side><SupportSide :view="view" :counts="counts" /></template>
    <template #topbar><span class="min-w-0 text-caption text-muted max-md:order-last max-md:w-full">{{ t('support.topNote') }}</span></template>

    <div class="flex items-center gap-3 px-gutter py-3">
      <UiSearchField v-model="search" :label="t('support.search')" :placeholder="t('support.search')" class="w-full md:w-72" />
      <p v-if="tickets?.length" class="ms-auto shrink-0 text-caption text-muted max-md:hidden">{{ summary }}</p>
    </div>
    <!-- the views, where the side panel is folded -->
    <nav class="relative flex shrink-0 gap-1.5 overflow-x-auto px-gutter pt-0.5 pb-3 desk:hidden" :aria-label="t('support.requests')">
      <UiButton v-for="v in TICKET_VIEWS" :key="v" :to="{ path: '/support', query: v === 'all' ? {} : { view: v } }" size="sm" variant="secondary" class="shrink-0" :class="v === view ? '!border-indigo/40 !bg-indigo-soft !text-indigo-strong' : ''" :aria-current="v === view ? 'page' : undefined">
        {{ t(`support.views.${v}`) }}<span v-if="counts" class="tabular-nums">· {{ formatNumber(counts[v], locale) }}</span>
      </UiButton>
    </nav>

    <UiErrorState v-if="problem && !tickets" :message="t(problemMessageKey(problem))" :request-id="problem.requestId" :retrying="loading" @retry="refresh()" />
    <UiSkeletonRows v-else-if="!tickets" :class="waiting ? '' : 'invisible'" :shape="phone ? 'list' : 'table'" aria-busy="true" />
    <template v-else-if="!rows.length">
      <UiEmptyState v-if="filtered && tickets.length" variant="filtered" :title="t('support.noMatch')" :body="t('support.noMatchBody')">
        <UiButton to="/support" variant="secondary" size="sm" @click="search = ''">{{ t('support.views.all') }}</UiButton>
      </UiEmptyState>
      <UiEmptyState v-else icon="chat" :title="t('support.none')" :body="t('support.emptyBody')" />
    </template>

    <!-- phone: one card a request, the drawing's list -->
    <ul v-else-if="phone" class="border-t border-line">
      <li v-for="tk in rows" :key="tk.id" class="border-b border-line-soft">
        <NuxtLink :to="`/support/${tk.id}`" class="flex items-start gap-2 px-gutter py-3 hover:bg-surface-hover" :class="tk.status === 'waiting' ? 'bg-surface-selected' : ''">
          <span class="min-w-0 flex-1">
            <span class="line-clamp-2 font-semibold break-words"><bdi>{{ tk.subject }}</bdi></span>
            <span class="mt-1.5 flex flex-wrap items-center gap-1.5 text-caption text-muted">
              <UiChip tone="out"><bdi dir="ltr">#{{ tk.number }}</bdi></UiChip><UiChip :tone="TICKET_TONE[tk.status]">{{ t(`support.status.${tk.status}`) }}</UiChip>
              <bdi class="ms-auto">{{ formatDateTime(tk.updated_at, locale) }}</bdi>
            </span>
          </span>
          <UiIcon name="chevronRight" :size="16" class="mt-0.5 text-muted" />
        </NuxtLink>
      </li>
    </ul>
    <UiTable v-else :caption="t('support.mine')" :columns="columns" :rows="rows" row-key="id" :row-to="(tk: Ticket) => `/support/${tk.id}`" class="!rounded-none !border-x-0">
      <template #cell-subject="{ row }">
        <span class="line-clamp-2 break-words"><bdi>{{ row.subject }}</bdi></span>
        <span v-if="several && workspaceName(row.workspace_id)" class="block text-caption font-normal text-muted">{{ workspaceName(row.workspace_id) }}</span>
      </template>
      <template #cell-number="{ row }"><UiChip tone="out"><bdi dir="ltr">#{{ row.number }}</bdi></UiChip></template>
      <template #cell-status="{ row }"><UiChip :tone="TICKET_TONE[row.status]">{{ t(`support.status.${row.status}`) }}</UiChip></template>
      <template #cell-updated="{ row }"><bdi>{{ formatDateTime(row.updated_at, locale) }}</bdi></template>
    </UiTable>
    <p class="px-gutter py-3 text-caption text-muted">{{ t('support.hours') }}</p>
    <div v-if="phone" class="px-gutter pb-4"><SupportFaster /></div>
    <UiBottomBar v-if="phone" :label="t('support.newTitle')"><UiButton :to="newLink" size="lg" block><UiIcon name="plus" :size="16" />{{ t('support.newTitle') }}</UiButton></UiBottomBar>

    <template v-if="!phone" #aside>
      <UiEndPanel :title="t('support.newTitle')" :closable="false">
        <SupportNew :from="from" />
        <SupportFaster />
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
