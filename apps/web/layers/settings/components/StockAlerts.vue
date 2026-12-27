<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { components } from '~/types/api'

/** S19, who asked to hear when a product is back (#199). The API gives ids: the names are read once each, where the role may see them. */
type StockAlert = components['schemas']['StockAlert']
const { t } = useI18n()
const when = useWhen()
const session = useSessionStore()
const { can } = usePermissions()
const status = ref('all')
const list = ref<StockAlert[]>([])
const next = ref<string | null>(null)
const loading = ref(true)
const failed = ref(false)
const products = ref<Record<string, { title: string; variants: Record<string, string> } | null>>({})
const customers = ref<Record<string, string | null>>({})

async function names(rows: StockAlert[]) {
  const api = useApi()
  const p = can('commerce.catalog.view') ? [...new Set(rows.map((r) => r.product_id))].filter((id) => !(id in products.value)) : []
  const c = can('contacts.contacts.view') ? [...new Set(rows.map((r) => r.contact_id))].filter((id) => !(id in customers.value)) : []
  await Promise.all([
    ...p.map(async (product) => {
      try {
        const d = (await call(api.GET('/catalog/products/{product}', { params: { ...inWorkspace(), path: { product } } }))).data
        products.value = { ...products.value, [product]: { title: d.title, variants: Object.fromEntries(d.variants.map((v) => [v.id, v.title])) } }
      } catch { products.value = { ...products.value, [product]: null } }
    }),
    ...c.map(async (contact) => {
      try {
        const d = (await call(api.GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact } } }))).data
        customers.value = { ...customers.value, [contact]: d.name || formatPhone(d.phone) }
      } catch { customers.value = { ...customers.value, [contact]: null } }
    }),
  ])
}
async function load(more = false) {
  const ws = session.workspaceId
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/selling/stock-alerts', { params: { ...inWorkspace(), query: { per_page: 10, ...(status.value === 'all' ? {} : { status: status.value as StockAlert['status'] }), ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (ws !== session.workspaceId) return
    list.value = more ? [...list.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
    void names(res.data)
  } catch {
    failed.value = !more
  } finally {
    loading.value = false
  }
}
watch([status, () => session.workspaceId], () => void load(), { immediate: true })
useLive('stock_alerts', async () => {
  const [ws, wanted] = [session.workspaceId, status.value]
  if (loading.value) return
  const res = await call(useApi().GET('/selling/stock-alerts', { params: { ...inWorkspace(), query: { per_page: 10, ...(wanted === 'all' ? {} : { status: wanted as StockAlert['status'] }) } } }))
  if (ws !== session.workspaceId || wanted !== status.value) return
  if (list.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  list.value = firstPageOver(list.value, res.data, !!res.meta?.next_cursor)
  void names(res.data)
})
const { busy, run } = useSettingsAction()
const cancel = (row: StockAlert) => run(row.id, async () => {
  const res = await call(useApi().POST('/selling/stock-alerts/{alert}/cancel', { params: { ...inWorkspace(), path: { alert: row.id } } }))
  list.value = list.value.map((r) => (r.id === row.id ? res.data : r))
}, t('stockAlerts.cancelled'))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'product', label: t('stockAlerts.product'), primary: true }, { id: 'customer', label: t('stockAlerts.customer') }, { id: 'asked', label: t('stockAlerts.asked') }, { id: 'status', phone: 'end', label: t('settingsUi.status') },
  { id: 'actions', label: t('rates.actions'), hideLabel: true, align: 'end', class: 'w-px' },
])
const TONE = { waiting: 'info', notified: 'ok', cancelled: 'mute', expired: 'mute' } as const
</script>

<template>
  <div class="flex justify-end px-4 py-2.5"><UiSelect v-model="status" class="w-full md:w-44" :label="t('settingsUi.status')" hide-label :options="[{ value: 'all', label: t('stockAlerts.all') }, ...(['waiting', 'notified', 'cancelled', 'expired'] as const).map((s) => ({ value: s, label: t(`stockAlerts.status.${s}`) }))]" /></div>
  <SettingsTable :caption="t('stockAlerts.title')" :columns="columns" :rows="list" :stack-below="560" :loading="loading && !list.length" :error="failed" :skeleton-rows="3" :loaded="list.length" :has-more="!!next" :loading-more="loading" @load-more="load(true)">
    <template #cell-product="{ row }"><bdi class="font-medium">{{ products[row.product_id]?.title ?? t('stockAlerts.unknownProduct') }}</bdi><span v-if="row.variant_id && products[row.product_id]?.variants[row.variant_id]" class="block text-caption font-normal text-muted"><bdi>{{ products[row.product_id]?.variants[row.variant_id] }}</bdi></span></template>
    <template #cell-customer="{ row }"><NuxtLink v-if="customers[row.contact_id]" :to="`/contacts/${row.contact_id}`" class="text-indigo hover:underline"><bdi>{{ customers[row.contact_id] }}</bdi></NuxtLink><span v-else>—</span></template>
    <template #cell-asked="{ row }">{{ when(row.consented_at) }}<span class="block text-caption text-muted">{{ t(`stockAlerts.source.${row.consent_source}`) }}</span></template>
    <template #cell-status="{ row }"><UiChip :tone="TONE[row.status]">{{ row.status === 'notified' && row.notified_at ? t('stockAlerts.told', { date: when(row.notified_at) }) : t(`stockAlerts.status.${row.status}`) }}</UiChip></template>
    <template #cell-actions="{ row }"><UiButton v-if="row.status === 'waiting'" size="sm" variant="secondary" :loading="busy === row.id" @click="cancel(row)">{{ t('ui.cancel') }}</UiButton><span v-else /></template>
    <template #empty><UiEmptyState compact :title="t('stockAlerts.empty')" :body="t('stockAlerts.emptyBody')" /></template>
    <template #error><UiErrorState compact :message="t('errors.generic')" @retry="load()" /></template>
  </SettingsTable>
</template>
