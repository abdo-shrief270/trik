<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { tagDot } from '../../../inbox/utils/tools'
import {
  CONSENT_FILTERS, customerFilterChips, customerFiltersFromQuery, customerFiltersToRoute, customerSearch, customersQuery, FLAG_FILTERS, isMasked, NO_CUSTOMER_FILTERS, refusalTone, segmentFilters, shownPhone, TIERS,
  type ContactProfile, type CustomerFilters,
} from '../../utils/customers'

type Contact = components['schemas']['ContactListItem']

/**
 * Customers (W10; #91, #73, #555): everyone the workspace has talked to or taken an order from, newest first, with
 * what each is worth and their risk flags. A row opens the end panel, its name the profile (on a phone the row opens
 * the profile). One search box: a name for everyone, a phone number too for people who see whole numbers (#85). The
 * filters live in the URL; the search never does (`useCustomerSearch()`).
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view } = useFeatures()
const when = useWhen()
const { tags } = useInboxTags()
useHead({ title: () => `${t('customers.title')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.contacts.view'))
const maySearch = computed(() => can('contacts.pii.view'))
const mayImport = computed(() => can('contacts.contacts.import'))
const mayExport = computed(() => can('contacts.contacts.export'))
// the answer to "add" says whether a number is a customer: the API asks for whole numbers too (`pii-required`)
const mayAdd = computed(() => can('contacts.contacts.update') && maySearch.value && !session.suspended)
const mayTags = computed(() => can('inbox.conversations.view') && tags.value.length > 0)
const maySegment = computed(() => view('crm') === 'on' && can('contacts.segments.manage'))
/** Until the permissions are known, a number searched before is kept (the API refuses it if it may not be asked). */
const seesPhones = computed(() => !permsLoaded.value || maySearch.value)
const phone = useMediaQuery('(max-width: 47.99rem)', false)
/** Room for "Added": not beside the side panel on a small desktop, nor on a tablet. */
const roomy = useMediaQuery('(min-width: 80rem)', true)

const fromQuery = (v: unknown) => (typeof v === 'string' ? v.slice(0, 100) : '')
/** What the box held when typing paused (or Enter): the list follows this, not every keystroke. */
const settled = useCustomerSearch()
// an old link or bookmark may still carry a search: it is used once and taken out of the address (below)
settled.value = fromQuery(route.query.q) || fromQuery(route.query.phone) || settled.value
const typed = ref(settled.value)
const typing = computed(() => customerSearch(typed.value, seesPhones.value))
const search = computed(() => customerSearch(settled.value, seesPhones.value))
const filters = ref<CustomerFilters>(customerFiltersFromQuery(route.query))
const query = computed(() => customersQuery(filters.value, search.value))
const queryKey = computed(() => JSON.stringify(query.value))
const toAddress = () => router.replace({ query: { ...route.query, ...customerFiltersToRoute(filters.value), q: undefined, phone: undefined } })
watch(filters, toAddress)
// a link to this page while it is open ("All customers", the rail) changes the address: the list follows it
watch(() => route.query, (q) => {
  const asked = customerFiltersFromQuery(q)
  if (route.path === '/contacts' && JSON.stringify(asked) !== JSON.stringify(filters.value)) filters.value = asked
})
onMounted(() => { if ('q' in route.query || 'phone' in route.query) void toAddress() })
// another workspace: other customers, and other tags
watch(() => session.workspaceId, () => { clearSearch(); filters.value = { ...filters.value, tag: null } })

const FLAG_DOT = { any: undefined, refusals: 'bg-danger', high_risk_order: 'bg-warning', manual: 'bg-warning' } as const
const fields = computed<FilterField[]>(() => {
  const consents = CONSENT_FILTERS.map((x) => ({ value: x, label: t(`consent.status.${x}`) }))
  return [
    { id: 'tier', title: t('customers.filter.tier'), many: false, options: TIERS.map((x) => ({ value: x, label: t(`customers.tier.${x}`) })), hint: t('customers.filter.tierHint') },
    { id: 'flag', title: t('customers.filter.flag'), many: false, options: FLAG_FILTERS.map((x) => ({ value: x, label: t(`customers.filter.flagIs.${x}`), dot: FLAG_DOT[x] })) },
    { id: 'marketing', title: t('consent.purpose.marketing'), many: false, options: consents },
    { id: 'utility', title: t('consent.purpose.utility'), many: false, options: consents },
    { id: 'tag', title: t('customers.filter.tags'), many: false, options: mayTags.value ? tags.value.map((x) => ({ value: x.id, label: x.name, dot: tagDot(x.color) })) : [] },
    { id: 'blocked', title: t('orders.filter.also'), many: true, options: [{ value: 'blocked', label: t('customers.filter.blockedOnly') }] },
  ].filter((f) => f.options.length)
})
const chosen = computed<Chosen>(() => {
  const f = filters.value
  return { ...Object.fromEntries((['tier', 'flag', 'marketing', 'utility', 'tag'] as const).map((k) => [k, f[k] ? [f[k] as string] : []])), blocked: f.blocked ? ['blocked'] : [] }
})
function press(id: string, value: string) {
  const f = filters.value
  filters.value = { ...f, [id]: id === 'blocked' ? !f.blocked : f[id as 'tier'] === value ? null : value }
}
const pressId = (id: string) => press(filterOf(id).field, filterOf(id).value)
const quick = computed(() => shortcuts(fields.value, chosen.value, [['tier', 'vip'], ['tier', 'regular'], ['tier', 'new'], ['flag', 'any'], ['blocked', 'blocked']]))
const sheet = ref(false)
/** A phone's tabs: every customer, then the segments (each opens its own list). */
const { segments } = useCustomerSegments()
const tabs = computed(() => [{ id: 'all', label: t('customers.side.all'), to: '/contacts' }, ...segments.value.map((s) => ({ id: s.id, label: s.name, icon: 'star' as const, count: s.count ?? undefined, to: `/contacts/segments?s=${s.id}` }))])

const chipLabel = useCustomerFilterLabel()
const applied = computed(() => customerFilterChips(query.value).filter((c) => c.id !== 'q' && c.id !== 'phone').map((c) => ({ id: filterId(c.id, 'value' in c ? c.value : 'blocked'), label: chipLabel(c) })))
const filtered = computed(() => applied.value.length)
const searching = computed(() => search.value.state === 'ready')
function clearSearch() {
  typed.value = settled.value = ''
}
const clearFilters = () => (filters.value = { ...NO_CUSTOMER_FILTERS })
const searchHint = computed(() => {
  const s = typing.value
  if (s.state === 'phoneOff') return t('customers.search.phoneOff')
  return s.state === 'short' ? t(`customers.search.short.${s.kind}`) : undefined
})
const segment = computed(() => segmentFilters(filters.value))
const segmentLabels = computed(() => customerFilterChips(segment.value ?? {}).map(chipLabel))

const list = useCursorPages<Contact>(async (cursor) => {
  const res = await call(useApi().GET('/contacts', { params: { ...inWorkspace(), query: { per_page: 50, ...query.value, ...(cursor ? { cursor } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}, () => [queryKey.value, session.workspaceId, allowed.value].join(), () => allowed.value, ['contacts'])
const { rows, loading, error } = list
const waiting = useDelayedLoading(() => loading.value)
/** The API refused the phone search (403 pii-required): this member sees phones masked. */
const searchRefused = computed(() => error.value?.code === 'pii-required')

// ---- the end panel ----
const sideOpen = ref(false)
const asideOpen = ref(false)
const pickedId = ref<string | null>(null)
const picked = computed(() => rows.value.find((c) => c.id === pickedId.value) ?? null)
function show(c: Contact) {
  pickedId.value = c.id
  asideOpen.value = true
}
function changed(p: ContactProfile) {
  const row = rows.value.find((c) => c.id === p.id)
  if (row) list.replace({ ...row, name: p.name, blocked: !!p.blocked, flags: p.flags })
}
function tagged(id: string, ids: string[]) {
  const row = rows.value.find((c) => c.id === id)
  if (row) list.replace({ ...row, tag_ids: ids })
}

// the export dialog: the email Trik sends links here with ?exports=1
const exporting = ref(route.query.exports === '1')
const adding = ref(false)
const savingSegment = ref(false)

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('contacts.col.name'), primary: true },
  { id: 'phone', label: t('contacts.col.phone'), class: 'whitespace-nowrap' },
  { id: 'tier', label: t('customers.col.tier') },
  ...(mayTags.value ? [{ id: 'tags', label: t('customers.filter.tags') }] : []),
  { id: 'orders', label: t('customers.value.orders'), numeric: true },
  { id: 'delivered', label: t('customers.value.delivered'), numeric: true },
  { id: 'refused', label: t('customers.value.refusal'), numeric: true },
  // on a smaller screen, or with a customer open, the table needs the room; the panel says when they were first seen
  ...(!roomy.value || (picked.value && asideOpen.value) ? [] : [{ id: 'created_at', label: t('contacts.col.added'), class: 'whitespace-nowrap' }]),
])
const num = (n: number) => formatNumber(n, locale.value)
const pct = (r: number | null | undefined) => (r === null || r === undefined ? '—' : formatPercent(r, locale.value, 0))
const REFUSAL = { default: '', warning: 'font-semibold text-warning', danger: 'font-semibold text-danger' } as const
const label = (c: Contact) => c.name || shownPhone(c.phone, formatPhone)
const tagsOf = (c: Contact) => tags.value.filter((x) => c.tag_ids?.includes(x.id))
const emptyKey = computed(() => (search.value.state === 'ready' && search.value.kind === 'phone' ? { title: 'contacts.empty.filtered', body: 'contacts.empty.filteredBody' } : { title: 'customers.empty.name', body: filtered.value ? 'customers.empty.nameFilteredBody' : 'customers.empty.nameBody' }))
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" :title="t('customers.title')" :side-label="t('customers.menu')" :aside-label="t('customers.profile.title')">
    <template #side>
      <CustomersSide current="all">
        <UiFilterSide v-if="allowed && !phone" :fields="fields" :chosen="chosen" @press="press" @clear="clearFilters" />
      </CustomersSide>
    </template>
    <template #topbar>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('customers.title')" :text="t('contacts.sub')" :href="helpUrl('customers', locale)" />
        <UiButton v-if="mayExport" size="sm" variant="secondary" :aria-label="t('customers.export.action')" data-export @click="exporting = true"><UiIcon name="download" :size="14" /><span class="max-md:hidden">{{ t('customers.export.action') }}</span></UiButton>
        <UiButton v-if="mayImport" size="sm" variant="secondary" to="/contacts/import" :aria-label="t('customers.import.action')"><UiIcon name="upload" :size="14" /><span class="max-md:hidden">{{ t('customers.import.action') }}</span></UiButton>
        <UiButton v-if="mayAdd" size="sm" :variant="phone ? 'primary' : 'secondary'" :aria-label="t('customers.add.title')" data-add-customer @click="adding = true"><UiIcon name="plus" :size="14" /><span class="max-md:hidden">{{ t('customers.add.title') }}</span></UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('contacts.noAccess.title')" :body="t('contacts.noAccess.body')" />
    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <div v-else class="flex flex-col gap-3 pb-3 md:px-gutter md:pt-3 [&>*]:shrink-0">
      <UiTabs v-if="phone && segments.length" model-value="all" class="px-gutter" :label="t('customers.filter.views')" :tabs="tabs" />
      <div class="flex flex-col gap-2.5 max-md:px-gutter" :class="phone && !segments.length ? 'pt-3' : ''">
        <UiFilterSearch v-model="typed" class="w-full md:w-80" data-customers-search :fields="fields" :chosen="chosen" :label="t('customers.search.label')" :placeholder="t(!permsLoaded || maySearch ? 'customers.search.placeholderAny' : 'customers.search.placeholderName')" :debounce="350" :hint="searchHint" @search="settled = $event" @press="press" />
        <UiFilterBar v-if="phone" button :applied="applied" :shortcuts="quick" @open="sheet = true" @remove="pressId" @press="pressId" @clear="clearFilters" />
        <div v-else class="flex flex-wrap items-center gap-2 empty:hidden">
          <UiButton class="desk:hidden" size="sm" variant="secondary" aria-haspopup="dialog" data-customers-filters @click="sideOpen = true"><UiIcon name="filter" :size="14" />{{ t('shell.filters.button') }}</UiButton>
          <UiFilterBar :applied="applied" @remove="pressId" @clear="clearFilters" />
          <UiButton v-if="maySegment && segment" class="ms-auto" size="sm" variant="secondary" data-save-segment @click="savingSegment = true"><UiIcon name="star" :size="14" />{{ t('customers.saveSegment.action') }}</UiButton>
        </div>
      </div>
      <UiFilterSheet v-if="phone" v-model="sheet" :fields="fields" :chosen="chosen" :done="t('customers.filter.done')" @press="press" @clear="clearFilters">
        <template v-if="maySegment && segment" #action><UiButton size="sm" variant="ghost" aria-haspopup="dialog" data-save-segment @click="savingSegment = true"><UiIcon name="star" :size="14" />{{ t('customers.saveSegment.action') }}</UiButton></template>
      </UiFilterSheet>
      <p v-if="permsLoaded && !maySearch" class="flex items-start gap-2 text-caption text-muted max-md:px-gutter"><UiIcon name="eyeOff" :size="15" class="mt-0.5 shrink-0" />{{ t('contacts.masked') }}</p>

      <UiAlert v-if="searchRefused" tone="warning" class="mx-4 sm:mx-5 md:mx-0" :title="t('customers.piiRequired')">
        {{ t('customers.piiRequiredBody') }}
        <template #action><UiButton size="sm" variant="secondary" @click="clearSearch">{{ t('contacts.clearSearch') }}</UiButton></template>
      </UiAlert>
      <CustomerCards v-else-if="phone && rows.length" :rows="rows" :has-more="list.hasMore.value" :loading-more="list.loadingMore.value" @more="list.more" />
      <UiTable
        v-else
        class="mx-4 sm:mx-5 md:mx-0"
        :caption="t('customers.title')"
        :columns="columns"
        :rows="rows"
        stack
        :stack-below="740"
        clickable
        :current="pickedId"
        :loading="waiting || loading"
        :error="!!error"
        :skeleton-rows="10"
        :row-label="label"
        :loaded="rows.length"
        :has-more="list.hasMore.value"
        :loading-more="list.loadingMore.value"
        @row-click="show"
        @load-more="list.more"
      >
        <template #cell-name="{ row: c }">
          <span class="flex min-w-0 items-center gap-2.5">
            <UiAvatar :id="c.id" :name="label(c)" size="xs" />
            <span class="min-w-0">
              <button type="button" class="relative block max-w-52 truncate text-start font-medium hit-44 hover:underline" :aria-label="t('customers.show', { name: label(c) })" @click="show(c)"><bdi>{{ c.name || t('contacts.noName') }}</bdi></button>
              <span v-if="c.flags?.length || c.blocked" class="mt-0.5 flex flex-wrap gap-1"><ContactFlagList v-if="c.flags?.length" :flags="c.flags" compact /><UiChip v-if="c.blocked" tone="mute">{{ t('customers.blocked.badge') }}</UiChip></span>
            </span>
          </span>
        </template>
        <template #cell-phone="{ row: c }"><bdi dir="ltr" :class="isMasked(c.phone) ? 'text-muted' : ''">{{ shownPhone(c.phone, formatPhone) }}</bdi></template>
        <template #cell-tier="{ row: c }"><ContactTierBadge :tier="c.value.tier" /></template>
        <template #cell-tags="{ row: c }">
          <span v-if="tagsOf(c).length" class="inline-flex items-center gap-1"><InboxTagChip :tag="tagsOf(c)[0]!" /><span v-if="tagsOf(c).length > 1" class="text-caption text-muted" :title="tagsOf(c).slice(1).map((x) => x.name).join(t('customers.listJoin'))"><bdi dir="ltr">+{{ num(tagsOf(c).length - 1) }}</bdi></span></span>
          <span v-else class="text-muted">—</span>
        </template>
        <template #cell-orders="{ row: c }">{{ num(c.value.orders) }}</template>
        <template #cell-delivered="{ row: c }"><span :class="c.value.delivery_success_rate === null ? 'text-muted' : ''">{{ pct(c.value.delivery_success_rate) }}</span></template>
        <template #cell-refused="{ row: c }"><span :class="c.value.refusal_rate === null ? 'text-muted' : REFUSAL[refusalTone(c.value.refusal_rate)]">{{ pct(c.value.refusal_rate) }}</span></template>
        <template #cell-created_at="{ row: c }"><span class="text-muted">{{ when.cell(c.created_at) || '—' }}</span></template>

        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="list.reload()" />
        </template>
        <template #empty>
          <UiEmptyState v-if="searching" variant="filtered" :title="t(emptyKey.title)" :body="t(emptyKey.body)">
            <UiButton variant="secondary" size="sm" @click="clearSearch">{{ t('contacts.clearSearch') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="filters.blocked && filtered === 1" variant="filtered" icon="ban" :title="t('customers.empty.blocked')" :body="t('customers.empty.blockedBody')">
            <UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('customers.filter.showAll') }}</UiButton>
          </UiEmptyState>
          <UiFilterNone v-else-if="filtered" :title="t('customers.empty.filters')" :applied="applied" @remove="pressId" @clear="clearFilters" />
          <UiEmptyState v-else icon="user" :title="t('contacts.empty.title')" :body="t('contacts.empty.body')">
            <UiButton v-if="mayImport" to="/contacts/import" variant="secondary" size="sm"><UiIcon name="upload" :size="14" />{{ t('customers.import.action') }}</UiButton>
          </UiEmptyState>
        </template>
      </UiTable>
      <p class="text-caption text-muted max-md:px-gutter">{{ t(maySearch ? 'customers.search.hintAny' : 'customers.search.hintName') }}</p>
    </div>
    <ContactExportsDialog v-if="mayExport" v-model="exporting" :query="query" />
    <CustomerAddDialog v-if="mayAdd" v-model="adding" />
    <CustomerSaveSegment v-if="maySegment && segment" v-model="savingSegment" :filters="segment" :labels="segmentLabels" :searching="searching" />

    <template v-if="picked && !phone" #aside>
      <CustomerAside :key="picked.id" :row="picked" @close="pickedId = null" @changed="changed" @tagged="tagged" />
    </template>
  </UiFrame>
</template>
