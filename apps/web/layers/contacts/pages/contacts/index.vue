<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import {
  customerFilterChips, customerFilterCount, customerFiltersFromQuery, customerFiltersToRoute, customerSearch, customersQuery, isMasked, NO_CUSTOMER_FILTERS, refusalTone, shownPhone,
  type CustomerFilters,
} from '../../utils/customers'

type Contact = components['schemas']['ContactListItem']

/**
 * Contacts (#91, #73, #555): every customer the workspace has talked to or taken an order from, newest first, with
 * what each is worth (orders, delivered and refused shares, tier) and their risk flags. A row opens the profile.
 * One search box: a name for everyone, a phone number too for people who see whole numbers (#85). The search and
 * the filters (block list, tier, flag, consent) live in the URL. Import and export sit in the header for those who may.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { timeZone } = useWorkspaceSettings()
useHead({ title: () => `${t('nav.contacts')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.contacts.view'))
const mayChat = computed(() => can('inbox.conversations.view'))
const maySearch = computed(() => can('contacts.pii.view'))
const mayImport = computed(() => can('contacts.contacts.import'))
const mayExport = computed(() => can('contacts.contacts.export'))
/** Until the permissions are known, a ?phone= from the address is kept (the API refuses it if it may not be asked). */
const seesPhones = computed(() => !permsLoaded.value || maySearch.value)

const fromQuery = (v: unknown) => (typeof v === 'string' ? v.slice(0, 100) : '')
const typed = ref(fromQuery(route.query.q) || fromQuery(route.query.phone))
/** What the box held when typing paused (or Enter): the list follows this, not every keystroke. */
const settled = ref(typed.value)
const typing = computed(() => customerSearch(typed.value, seesPhones.value))
const search = computed(() => customerSearch(settled.value, seesPhones.value))
const filters = ref<CustomerFilters>(customerFiltersFromQuery(route.query))
const query = computed(() => customersQuery(filters.value, search.value))
const queryKey = computed(() => JSON.stringify(query.value))
watch(queryKey, () => router.replace({ query: { ...route.query, ...customerFiltersToRoute(filters.value), q: query.value.q, phone: query.value.phone } }))

const blockedChip = computed({ get: () => (filters.value.blocked ? 'blocked' : 'all'), set: (v: string | string[] | undefined) => (filters.value = { ...filters.value, blocked: v === 'blocked' }) })
const filtersOpen = ref(false)
const chipLabel = useCustomerFilterLabel()
const applied = computed(() => customerFilterChips(query.value).filter((c) => c.id !== 'blocked' && c.id !== 'q' && c.id !== 'phone').map((c) => ({ id: c.id, label: chipLabel(c) })))
const dropFilter = (id: string) => (filters.value = { ...filters.value, [id]: null })
const clearFilters = () => (filters.value = { ...NO_CUSTOMER_FILTERS, blocked: filters.value.blocked })
const searchHint = computed(() => {
  const s = typing.value
  if (s.state === 'phoneOff') return t('customers.search.phoneOff')
  if (s.state === 'short') return t(`customers.search.short.${s.kind}`)
  return t(maySearch.value ? 'customers.search.hintAny' : 'customers.search.hintName')
})

// the export dialog: the email Trik sends links here with ?exports=1
const exporting = ref(route.query.exports === '1')

const rows = ref<Contact[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref<ApiError | null>(null)
/** The API refused the phone search (403 pii-required): this member sees phones masked. */
const searchRefused = ref(false)
let run = 0

async function page(cursor?: string) {
  const res = await call(useApi().GET('/contacts', {
    params: { ...inWorkspace(), query: { per_page: 50, ...query.value, ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  if (!allowed.value) return
  const mine = ++run
  loading.value = true
  error.value = null
  searchRefused.value = false
  try {
    const r = await page()
    if (mine !== run) return
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine !== run) return
    rows.value = []
    next.value = null
    if (e instanceof ApiError && e.code === 'pii-required') searchRefused.value = true
    else error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === run) loading.value = false
  }
}
async function loadMore() {
  if (!next.value || loadingMore.value) return
  const mine = run
  loadingMore.value = true
  try {
    const r = await page(next.value)
    if (mine !== run) return
    rows.value = [...rows.value, ...r.data.filter((c) => !rows.value.some((x) => x.id === c.id))]
    next.value = r.next
  } catch (e) {
    useToast().error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    loadingMore.value = false
  }
}
watch([queryKey, () => session.workspaceId, allowed], reload, { immediate: true })

const chips = computed(() => [{ id: 'all', label: t('customers.filter.all') }, { id: 'blocked', label: t('customers.filter.blocked') }])
const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('contacts.col.name'), primary: true },
  { id: 'phone', label: t('contacts.col.phone'), class: 'whitespace-nowrap' },
  { id: 'tier', label: t('customers.col.tier') },
  { id: 'orders', label: t('customers.value.orders'), numeric: true, align: 'end' as const },
  { id: 'delivered', label: t('customers.value.delivered'), numeric: true, align: 'end' as const, class: 'whitespace-nowrap' },
  { id: 'refused', label: t('customers.value.refusal'), numeric: true, align: 'end' as const, class: 'whitespace-nowrap' },
  { id: 'created_at', label: t('contacts.col.added'), class: 'whitespace-nowrap' },
  ...(mayChat.value ? [{ id: 'chat', label: t('customers.col.chat'), hideLabel: true, stackHidden: true, align: 'end' as const, class: 'whitespace-nowrap' }] : []),
])
const num = (n: number) => formatNumber(n, locale.value)
const pct = (r: number | null | undefined) => (r === null || r === undefined ? '—' : formatPercent(r, locale.value, 0))
const REFUSAL = { default: '', warning: 'font-semibold text-warning', danger: 'font-semibold text-danger' } as const
const searching = computed(() => search.value.state === 'ready')
function clearSearch() {
  typed.value = settled.value = ''
}
function clear() {
  clearSearch()
  filters.value = { ...NO_CUSTOMER_FILTERS }
}
</script>

<template>
  <UiPage width="page">
    <UiPageHeader :title="t('nav.contacts')" :subtitle="t('contacts.sub')" :help-href="helpUrl('customers', locale)">
      <template v-if="allowed && (mayImport || mayExport)" #actions>
        <UiButton v-if="mayExport" variant="secondary" data-export @click="exporting = true"><UiIcon name="download" :size="16" />{{ t('customers.export.action') }}</UiButton>
        <UiButton v-if="mayImport" to="/contacts/import"><UiIcon name="upload" :size="16" />{{ t('customers.import.action') }}</UiButton>
      </template>
    </UiPageHeader>

    <UiCard v-if="permsLoaded && !allowed">
      <UiEmptyState icon="eyeOff" :title="t('contacts.noAccess.title')" :body="t('contacts.noAccess.body')" />
    </UiCard>

    <template v-else>
      <div class="flex flex-wrap items-start gap-x-4 gap-y-3">
        <div class="w-full max-w-md min-w-0">
          <UiSearchField v-model="typed" data-customers-search :label="t('customers.search.label')" :placeholder="t(!permsLoaded || maySearch ? 'customers.search.placeholderAny' : 'customers.search.placeholderName')" :debounce="350" :hint="searchHint" @search="settled = $event" />
        </div>
        <div class="flex min-h-11 flex-wrap items-center gap-x-3 gap-y-2">
          <UiButton variant="secondary" aria-haspopup="dialog" data-customers-filters @click="filtersOpen = true">
            <UiIcon name="filter" :size="16" />{{ t('shell.filters.button') }}
            <template v-if="customerFilterCount(filters)">
              <UiBadge tone="indigo" :count="customerFilterCount(filters)" aria-hidden="true" />
              <span class="sr-only">{{ t('shell.filters.on', { n: num(customerFilterCount(filters)) }) }}</span>
            </template>
          </UiButton>
          <UiFilterChips v-model="blockedChip" :label="t('customers.filter.label')" :chips="chips" />
        </div>
      </div>
      <UiFilterChips v-if="applied.length" class="mt-3" removable clearable wrap :label="t('customers.filter.applied')" :chips="applied" @remove="dropFilter" @clear="clearFilters" />
      <p v-if="permsLoaded && !maySearch" class="mt-3 flex items-start gap-2 text-caption text-muted"><UiIcon name="eyeOff" :size="15" class="mt-0.5" />{{ t('contacts.masked') }}</p>

      <UiAlert v-if="searchRefused" tone="warning" class="mt-4" :title="t('customers.piiRequired')">
        {{ t('customers.piiRequiredBody') }}
        <template #action><UiButton size="sm" variant="secondary" @click="clearSearch">{{ t('contacts.clearSearch') }}</UiButton></template>
      </UiAlert>

      <UiTable
        v-else
        class="mt-4"
        :caption="t('nav.contacts')"
        :columns="columns"
        :rows="rows"
        stack
        :loading="loading && !rows.length"
        :error="!!error"
        :skeleton-rows="8"
        :row-to="(c) => `/contacts/${c.id}`"
        :row-label="(c) => c.name || shownPhone(c.phone, formatPhone)"
        :loaded="rows.length"
        :has-more="!!next"
        :loading-more="loadingMore"
        @load-more="loadMore"
      >
        <template #cell-name="{ row: c }">
          <span class="inline-flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
            <bdi class="font-semibold">{{ c.name || t('contacts.noName') }}</bdi>
            <UiBadge v-if="c.blocked" tone="danger"><UiIcon name="ban" :size="12" />{{ t('customers.blocked.badge') }}</UiBadge>
            <ContactFlagList v-if="c.flags?.length" :flags="c.flags" compact />
          </span>
          <span class="sr-only">{{ t('customers.openProfile') }}</span>
        </template>
        <template #cell-phone="{ row: c }">
          <bdi dir="ltr" class="tabular-nums" :class="isMasked(c.phone) ? 'text-muted' : ''">{{ shownPhone(c.phone, formatPhone) }}</bdi>
          <bdi v-if="c.email" dir="ltr" class="block max-w-56 truncate text-caption text-muted stacked:max-w-full">{{ c.email }}</bdi>
        </template>
        <template #cell-tier="{ row: c }"><ContactTierBadge :tier="c.value.tier" /></template>
        <template #cell-orders="{ row: c }">{{ num(c.value.orders) }}</template>
        <template #cell-delivered="{ row: c }"><span :class="c.value.delivery_success_rate === null ? 'text-muted' : ''">{{ pct(c.value.delivery_success_rate) }}</span></template>
        <template #cell-refused="{ row: c }"><span :class="c.value.refusal_rate === null ? 'text-muted' : REFUSAL[refusalTone(c.value.refusal_rate)]">{{ pct(c.value.refusal_rate) }}</span></template>
        <template #cell-created_at="{ row: c }"><span class="text-muted">{{ formatDate(c.created_at, locale, 'medium', timeZone) || '—' }}</span></template>
        <template #cell-chat="{ row: c }">
          <UiButton v-if="c.conversation_id" :to="`/inbox?c=${c.conversation_id}`" variant="ghost" size="sm" :aria-label="t('customers.openChatOf', { name: c.name || shownPhone(c.phone, formatPhone) })"><UiIcon name="inbox" :size="15" />{{ t('customers.openChat') }}</UiButton>
        </template>

        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" />
        </template>
        <template #empty>
          <UiEmptyState v-if="searching" variant="filtered" :title="t(search.state === 'ready' && search.kind === 'phone' ? 'contacts.empty.filtered' : 'customers.empty.name')" :body="t(search.state === 'ready' && search.kind === 'phone' ? 'contacts.empty.filteredBody' : customerFilterCount(filters) || filters.blocked ? 'customers.empty.nameFilteredBody' : 'customers.empty.nameBody')">
            <UiButton variant="secondary" size="sm" @click="clearSearch">{{ t('contacts.clearSearch') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="customerFilterCount(filters)" variant="filtered" :title="t('customers.empty.filters')" :body="t('customers.empty.filtersBody')">
            <UiButton variant="secondary" size="sm" @click="clear">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="filters.blocked" variant="filtered" icon="ban" :title="t('customers.empty.blocked')" :body="t('customers.empty.blockedBody')">
            <UiButton variant="secondary" size="sm" @click="clear">{{ t('customers.filter.showAll') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else icon="user" :title="t('contacts.empty.title')" :body="t('contacts.empty.body')">
            <UiButton v-if="mayImport" to="/contacts/import" variant="secondary" size="sm"><UiIcon name="upload" :size="15" />{{ t('customers.import.action') }}</UiButton>
          </UiEmptyState>
        </template>
      </UiTable>
    </template>

    <ContactFiltersSheet v-model="filtersOpen" :filters="filters" @change="filters = { ...filters, ...$event }" @clear="clearFilters" />
    <ContactExportsDialog v-if="mayExport" v-model="exporting" :query="query" />
  </UiPage>
</template>
