<script setup lang="ts">
import type { components } from '~/types/api'

type Row = components['schemas']['AdminWorkspaceRow']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.workspaces')} · Trik admin` })

const q = ref('')
const includeLab = ref(false)
const items = ref<Row[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const failed = ref(false)
const searched = ref('') // what the list on screen was searched for

let run = 0
async function load(cursor?: string) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else loading.value = true
  failed.value = false
  const term = q.value.trim()
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/workspaces', {
      params: { query: { per_page: 50, ...(term ? { q: term } : {}), ...(includeLab.value ? { include_lab: true } : {}), ...(cursor ? { cursor } : {}) } },
    }))
    if (mine !== run) return // a newer search answered first
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
    searched.value = term
  } catch {
    if (mine !== run) return
    if (cursor) useToast().error(t('states.error.more'))
    else {
      items.value = []
      failed.value = true
    }
  } finally {
    if (mine === run) {
      loading.value = false
      loadingMore.value = false
    }
  }
}
onMounted(() => load())
watch(includeLab, () => load())
function clear() {
  q.value = ''
  load()
}

const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspaces.name'), primary: true },
  { id: 'organization', label: t('states.labels.organization') },
  { id: 'owner_email', label: t('workspaces.owner') },
  { id: 'connected', label: t('workspaces.connected') },
  { id: 'orders_30d', label: t('workspaces.orders30'), numeric: true },
  { id: 'activity', label: t('workspaces.lastActivity'), class: 'text-muted' },
])
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const n = (v: number) => formatNumber(v, locale.value)
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.workspaces')" :subtitle="t('workspaces.sub')">
      <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
        <div class="w-full sm:max-w-md"><UiSearchField v-model="q" :label="t('workspaces.search')" :placeholder="t('workspaces.searchHint')" @search="load()" /></div>
        <UiCheckbox v-model="includeLab" :label="t('workspaces.includeLab')" />
      </div>
    </UiPageHeader>

    <UiTable
      :caption="t('nav.workspaces')" :columns="columns" :rows="items" stack
      :loading="loading" :error="failed" :row-to="(w) => `/workspaces/${w.id}`"
      :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="next && load(next)"
    >
      <template #cell-name="{ row }">
        {{ row.name }}
        <UiBadge v-if="row.lab" class="ms-1.5 align-middle" tone="warning">{{ t('states.lab') }}</UiBadge>
        <UiBadge v-if="row.suspended" class="ms-1.5 align-middle" tone="danger">{{ t('actions.suspended') }}</UiBadge>
      </template>
      <template #cell-organization="{ row }">
        <span>{{ row.organization?.name ?? '–' }}</span> <span class="text-caption whitespace-nowrap text-muted">· {{ t(`workspaces.members.${pluralForm(row.members, locale)}`, { n: n(row.members) }) }}</span>
      </template>
      <template #cell-owner_email="{ row }"><bdi class="break-all" dir="ltr">{{ row.owner_email ?? '–' }}</bdi></template>
      <template #cell-connected="{ row }">{{ t('workspaces.numbersStores', { n: n(row.numbers_active), s: n(row.stores_active) }) }}</template>
      <template #cell-orders_30d="{ row }">{{ n(row.orders_30d) }}</template>
      <template #cell-activity="{ row }">{{ ago(row.last_message_at ?? row.last_order_at) }}</template>
      <template #empty>
        <UiEmptyState v-if="searched" variant="filtered" :title="t('workspaces.none')" :body="t('states.empty.searchBody', { q: searched })">
          <UiButton variant="secondary" @click="clear">{{ t('states.empty.clearSearch') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else icon="building" :title="t('states.empty.workspacesTitle')" :body="t('states.empty.workspacesBody')" />
      </template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
    </UiTable>
  </UiPage>
</template>
