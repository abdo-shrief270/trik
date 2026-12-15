<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { phoneFromQuery, phoneSearch } from '../../utils/contacts'
import { isMasked, listFilterFromQuery, shownPhone, type ListFilter } from '../../utils/customers'

type Contact = components['schemas']['ContactListItem']

/**
 * Contacts (#91, #73): every customer the workspace has talked to or taken an order from, newest first. A row opens
 * the customer's profile. The search by phone and the block-list filter live in the URL (?phone=, ?blocked=1);
 * people who see phones masked (#85) can't search by number. Import and export sit in the header for those who may.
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

const typed = ref(phoneFromQuery(route.query.phone))
/** What the box held when typing paused (or Enter): the list follows this, not every keystroke. */
const settled = ref(typed.value)
const search = computed(() => phoneSearch(typed.value))
/** What the list is filtered by: a number of 4 digits or more, or nothing. */
// a ?phone= in the address is ignored for people who see phones masked (#85): the API would refuse it
const phone = computed(() => { const s = phoneSearch(settled.value); return s.state === 'ready' && (!permsLoaded.value || maySearch.value) ? s.phone : '' })
const filter = ref<ListFilter>(listFilterFromQuery(route.query.blocked))
watch([phone, filter], ([p, f]) => router.replace({ query: { ...route.query, phone: p || undefined, blocked: f === 'blocked' ? '1' : undefined } }))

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
    params: { ...inWorkspace(), query: { per_page: 50, ...(phone.value ? { phone: phone.value } : {}), ...(filter.value === 'blocked' ? { blocked: true } : {}), ...(cursor ? { cursor } : {}) } },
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
watch([phone, filter, () => session.workspaceId, allowed], reload, { immediate: true })

const chips = computed(() => [{ id: 'all', label: t('customers.filter.all') }, { id: 'blocked', label: t('customers.filter.blocked') }])
const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('contacts.col.name'), primary: true },
  { id: 'phone', label: t('contacts.col.phone'), class: 'whitespace-nowrap' },
  { id: 'email', label: t('customers.col.email') },
  { id: 'created_at', label: t('contacts.col.added'), class: 'whitespace-nowrap' },
  ...(mayChat.value ? [{ id: 'chat', label: t('customers.col.chat'), hideLabel: true, stackHidden: true, align: 'end' as const, class: 'whitespace-nowrap' }] : []),
])
function clear() {
  typed.value = settled.value = ''
  filter.value = 'all'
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
      <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div v-if="!permsLoaded || maySearch" class="w-full max-w-md">
          <UiSearchField v-model="typed" :label="t('contacts.search')" :placeholder="t('contacts.searchPlaceholder')" :debounce="350" :hint="search.state === 'short' ? t('contacts.searchShort') : t('contacts.searchHint')" @search="settled = $event" />
        </div>
        <UiFilterChips v-model="filter" :label="t('customers.filter.label')" :chips="chips" class="pb-0.5" />
      </div>
      <p v-if="permsLoaded && !maySearch" class="mt-3 flex items-start gap-2 text-caption text-muted"><UiIcon name="eyeOff" :size="15" class="mt-0.5" />{{ t('contacts.masked') }}</p>

      <UiAlert v-if="searchRefused" tone="warning" class="mt-4" :title="t('customers.piiRequired')">
        {{ t('customers.piiRequiredBody') }}
        <template #action><UiButton size="sm" variant="secondary" @click="clear">{{ t('contacts.clearSearch') }}</UiButton></template>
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
          </span>
          <span class="sr-only">{{ t('customers.openProfile') }}</span>
        </template>
        <template #cell-phone="{ row: c }">
          <bdi dir="ltr" class="tabular-nums" :class="isMasked(c.phone) ? 'text-muted' : ''">{{ shownPhone(c.phone, formatPhone) }}</bdi>
        </template>
        <template #cell-email="{ row: c }">
          <bdi v-if="c.email" dir="ltr" class="break-all" :class="isMasked(c.email) ? 'text-muted' : ''">{{ c.email }}</bdi>
          <span v-else class="text-muted">—</span>
        </template>
        <template #cell-created_at="{ row: c }"><span class="text-muted">{{ formatDate(c.created_at, locale, 'medium', timeZone) || '—' }}</span></template>
        <template #cell-chat="{ row: c }">
          <UiButton v-if="c.conversation_id" :to="`/inbox?c=${c.conversation_id}`" variant="ghost" size="sm" :aria-label="t('customers.openChatOf', { name: c.name || shownPhone(c.phone, formatPhone) })"><UiIcon name="inbox" :size="15" />{{ t('customers.openChat') }}</UiButton>
        </template>

        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" />
        </template>
        <template #empty>
          <UiEmptyState v-if="phone" variant="filtered" :title="t('contacts.empty.filtered')" :body="t('contacts.empty.filteredBody')">
            <UiButton variant="secondary" size="sm" @click="clear">{{ t('contacts.clearSearch') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else-if="filter === 'blocked'" variant="filtered" icon="ban" :title="t('customers.empty.blocked')" :body="t('customers.empty.blockedBody')">
            <UiButton variant="secondary" size="sm" @click="clear">{{ t('customers.filter.showAll') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else icon="user" :title="t('contacts.empty.title')" :body="t('contacts.empty.body')">
            <UiButton v-if="mayImport" to="/contacts/import" variant="secondary" size="sm"><UiIcon name="upload" :size="15" />{{ t('customers.import.action') }}</UiButton>
          </UiEmptyState>
        </template>
      </UiTable>
    </template>

    <ContactExportsDialog v-if="mayExport" v-model="exporting" :filter="filter" :phone="phone" />
  </UiPage>
</template>
