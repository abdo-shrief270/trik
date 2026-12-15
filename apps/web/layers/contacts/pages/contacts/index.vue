<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { phoneFromQuery, phoneSearch } from '../../utils/contacts'

type Contact = components['schemas']['ContactListItem']

/**
 * Contacts (#91): every customer the workspace has talked to or taken an order from, newest first, with a search
 * by phone. The search lives in the URL (?phone=). A row opens that customer's orders: the API does not say which
 * conversation belongs to a contact yet.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { timeZone } = useWorkspaceSettings()
useHead({ title: () => `${t('nav.contacts')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.contacts.view'))
const mayOrders = computed(() => can('orders.orders.view'))

const typed = ref(phoneFromQuery(route.query.phone))
/** What the box held when typing paused (or Enter): the list follows this, not every keystroke. */
const settled = ref(typed.value)
const search = computed(() => phoneSearch(typed.value))
/** What the list is filtered by: a number of 4 digits or more, or nothing. */
// People without `contacts.pii.view` see phones masked (#85) and can't search by number (the API answers 403
// `pii-required`): no search box for them, and a ?phone= in the address is ignored.
const seesPhones = computed(() => !permsLoaded.value || can('contacts.pii.view'))
const phone = computed(() => { const s = phoneSearch(settled.value); return s.state === 'ready' && seesPhones.value ? s.phone : '' })
watch(phone, (p) => router.replace({ query: { ...route.query, phone: p || undefined } }))

const rows = ref<Contact[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref<ApiError | null>(null)
let run = 0

async function page(cursor?: string) {
  const res = await call(useApi().GET('/contacts', {
    params: { ...inWorkspace(), query: { per_page: 50, ...(phone.value ? { phone: phone.value } : {}), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  if (!allowed.value) return
  const mine = ++run
  loading.value = true
  error.value = null
  try {
    const r = await page()
    if (mine !== run) return
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine !== run) return
    rows.value = []
    next.value = null
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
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
watch([phone, () => session.workspaceId, allowed], reload, { immediate: true })

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t('contacts.col.name'), primary: true },
  { id: 'phone', label: t('contacts.col.phone'), class: 'whitespace-nowrap' },
  { id: 'created_at', label: t('contacts.col.added'), class: 'whitespace-nowrap' },
])
</script>

<template>
  <UiPage width="page">
    <UiPageHeader :title="t('nav.contacts')" :subtitle="t('contacts.sub')" />

    <UiCard v-if="permsLoaded && !allowed">
      <UiEmptyState icon="eyeOff" :title="t('contacts.noAccess.title')" :body="t('contacts.noAccess.body')" />
    </UiCard>

    <template v-else>
      <p v-if="!seesPhones" class="flex items-start gap-2 text-caption text-muted" data-masked-note><UiIcon name="eyeOff" :size="16" class="mt-0.5 shrink-0" />{{ t('contacts.masked') }}</p>
      <div v-else class="max-w-md">
        <UiSearchField v-model="typed" :label="t('contacts.search')" :placeholder="t('contacts.searchPlaceholder')" :debounce="350" :hint="search.state === 'short' ? t('contacts.searchShort') : t('contacts.searchHint')" @search="settled = $event" />
      </div>

      <UiTable
        class="mt-4"
        :caption="t('nav.contacts')"
        :columns="columns"
        :rows="rows"
        stack
        :loading="loading && !rows.length"
        :error="!!error"
        :skeleton-rows="8"
        :row-to="mayOrders ? (c) => (isMaskedPhone(c.phone) ? undefined : { path: '/orders', query: { phone: c.phone } }) : undefined"
        :row-label="(c) => c.name || formatPhone(c.phone)"
        :loaded="rows.length"
        :has-more="!!next"
        :loading-more="loadingMore"
        @load-more="loadMore"
      >
        <template #cell-name="{ row: c }">
          <bdi>{{ c.name || t('contacts.noName') }}</bdi>
          <span v-if="mayOrders && !isMaskedPhone(c.phone)" class="sr-only">{{ t('contacts.openOrders') }}</span>
        </template>
        <template #cell-phone="{ row: c }"><bdi dir="ltr" class="tabular-nums">{{ formatPhone(c.phone) }}</bdi></template>
        <template #cell-created_at="{ row: c }"><span class="text-muted">{{ formatDate(c.created_at, locale, 'medium', timeZone) || '—' }}</span></template>

        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" />
        </template>
        <template #empty>
          <UiEmptyState v-if="phone" variant="filtered" :title="t('contacts.empty.filtered')" :body="t('contacts.empty.filteredBody')">
            <UiButton variant="secondary" size="sm" @click="typed = settled = ''">{{ t('contacts.clearSearch') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else icon="user" :title="t('contacts.empty.title')" :body="t('contacts.empty.body')" />
        </template>
      </UiTable>
    </template>
  </UiPage>
</template>
