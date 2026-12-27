<script setup lang="ts">
import type { SettingsColumn } from '../../settings/utils/phoneTable'
import { invoiceTone, money, type Invoice } from '../utils/billing'

/** The workspace's invoices, newest first (#371). A row opens the invoice in the end panel (`?invoice=<id>`, so emails can link to it). */
const { t, locale } = useI18n()
const when = useWhen()
const session = useSessionStore()
const route = useRoute()

const rows = ref<Invoice[]>([])
const cursor = ref<string | null>(null)
const loading = ref(true)
const failed = ref(false)
const more = ref(false)
async function load(next?: string) {
  if (next) more.value = true
  else loading.value = true
  try {
    const res = await call(useApi().GET('/billing/invoices', { params: { ...inWorkspace(), query: { per_page: 20, ...(next ? { cursor: next } : {}) } } }))
    rows.value = next ? [...rows.value, ...res.data] : res.data
    cursor.value = res.meta?.next_cursor ?? null
    failed.value = false
  } catch {
    if (next) useToast().error(t('billing.invoices.failed'))
    else failed.value = true
  } finally {
    loading.value = false
    more.value = false
  }
}
watch(() => session.workspaceId, () => load(), { immediate: true })
// a new invoice, or one paid: the first page again, over the rows that are there
useLive('billing', async () => {
  if (loading.value || more.value) return
  const workspace = session.workspaceId
  const { data, meta } = await call(useApi().GET('/billing/invoices', { params: { ...inWorkspace(), query: { per_page: 20 } } }))
  if (workspace !== session.workspaceId) return
  if (rows.value.length <= data.length) cursor.value = meta?.next_cursor ?? null
  rows.value = firstPageOver(rows.value, data, !!meta?.next_cursor)
})
defineExpose({ reload: () => load(), rows })

const columns = computed<SettingsColumn[]>(() => [
  { id: 'number', label: t('billing.invoices.number'), primary: true },
  { id: 'issued_at', label: t('billing.invoice.issued'), class: 'text-muted' },
  { id: 'kind', label: t('settingsUi.billing.for') },
  { id: 'status', phone: 'end', label: t('billing.invoices.status') },
  { id: 'total', phone: 'line', phoneLabel: true, label: t('billing.invoice.total'), numeric: true },
  { id: 'amount_due', phone: 'line', phoneLabel: true, label: t('billing.invoice.amountDue'), numeric: true },
])

const openId = computed(() => (typeof route.query.invoice === 'string' ? route.query.invoice : null))
</script>

<template>
  <SettingsCard id="invoices" :title="t('billing.invoices.title')" :description="t('settingsUi.billing.invoicesSub')">
    <SettingsTable
:caption="t('billing.invoices.title')" :columns="columns" :rows="rows" :stack-below="620" :current="openId"
      :loading="loading" :error="failed" :skeleton-rows="3"
      :row-to="(i) => ({ path: '/settings/billing', query: { invoice: i.id } })" :row-label="(i) => i.number"
      :loaded="cursor ? rows.length : undefined" :has-more="!!cursor" :loading-more="more" @load-more="cursor && load(cursor)"
    >
      <template #cell-number="{ row }"><bdi dir="ltr" class="text-indigo">{{ row.number }}</bdi></template>
      <template #cell-issued_at="{ row }">{{ when(row.issued_at) }}</template>
      <template #cell-kind="{ row }">{{ t(`billing.invoice.kind.${row.kind}`) }}</template>
      <template #cell-status="{ row }"><UiChip :tone="CHIP[invoiceTone(row.status)] ?? 'mute'">{{ t(`billing.invoice.status.${row.status}`) }}</UiChip></template>
      <template #cell-total="{ row }"><bdi>{{ money(row.total, locale, row.currency) }}</bdi></template>
      <template #cell-amount_due="{ row }"><bdi>{{ money(row.amount_due, locale, row.currency) }}</bdi></template>
      <template #empty><UiEmptyState compact icon="orders" :title="t('billing.invoices.empty.title')" :body="t('billing.invoices.empty.body')" /></template>
      <template #error><UiErrorState compact :message="t('billing.invoices.failed')" @retry="load()" /></template>
    </SettingsTable>
    <template v-if="$slots.footer" #footer><slot name="footer" /></template>
  </SettingsCard>
</template>
