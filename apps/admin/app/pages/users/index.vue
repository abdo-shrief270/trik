<script setup lang="ts">
import type { components } from '~/types/api'

type Row = components['schemas']['AdminUserRow']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.users')} · Trik admin` })

const q = ref('')
const items = ref<Row[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const failed = ref(false)
const searched = ref('')

let run = 0
async function load(cursor?: string) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else loading.value = true
  failed.value = false
  const term = q.value.trim()
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/users', {
      params: { query: { per_page: 50, ...(term ? { q: term } : {}), ...(cursor ? { cursor } : {}) } },
    }))
    if (mine !== run) return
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
function clear() {
  q.value = ''
  load()
}

const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('users.name'), primary: true },
  { id: 'email', label: t('users.email') },
  { id: 'security', label: t('users.security') },
  { id: 'workspaces', label: t('nav.workspaces'), numeric: true },
  { id: 'created_at', label: t('users.joined'), class: 'text-muted' },
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.users')" :subtitle="t('users.sub')">
      <div class="w-full sm:max-w-md"><UiSearchField v-model="q" :label="t('users.search')" :placeholder="t('users.searchHint')" @search="load()" /></div>
    </UiPageHeader>

    <UiTable
      :caption="t('nav.users')" :columns="columns" :rows="items" stack
      :loading="loading" :error="failed" :row-to="(u) => `/users/${u.id}`"
      :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="next && load(next)"
    >
      <template #cell-name="{ row }">
        {{ row.name }}
        <UiBadge v-if="row.suspended" class="ms-1.5 align-middle" tone="danger">{{ t('actions.suspended') }}</UiBadge>
      </template>
      <template #cell-email="{ row }"><bdi class="break-all" dir="ltr">{{ row.email }}</bdi></template>
      <template #cell-security="{ row }">
        <span class="inline-flex flex-wrap gap-1">
          <UiBadge :tone="row.email_verified ? 'success' : 'warning'">{{ row.email_verified ? t('users.verified') : t('users.unverified') }}</UiBadge>
          <UiBadge :tone="row.two_factor ? 'success' : 'neutral'">{{ row.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiBadge>
        </span>
      </template>
      <template #cell-workspaces="{ row }">{{ formatNumber(row.workspaces, locale) }}</template>
      <template #cell-created_at="{ row }">{{ relativeTime(row.created_at, locale) }}</template>
      <template #empty>
        <UiEmptyState v-if="searched" variant="filtered" :title="t('users.none')" :body="t('states.empty.searchBody', { q: searched })">
          <UiButton variant="secondary" @click="clear">{{ t('states.empty.clearSearch') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else icon="user" :title="t('states.empty.usersTitle')" :body="t('states.empty.usersBody')" />
      </template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
    </UiTable>
  </UiPage>
</template>
