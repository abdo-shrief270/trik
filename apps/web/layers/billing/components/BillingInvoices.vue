<script setup lang="ts">
import type { TableColumn } from '../../ui/components/UiTable.vue'
import { invoiceTone, money, type Invoice } from '../utils/billing'

/** The workspace's invoices, newest first (#371). A row opens the invoice (`?invoice=<id>`, so emails can link to it). */
const props = defineProps<{ canManage: boolean }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const route = useRoute()
const router = useRouter()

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
defineExpose({ reload: () => load() })

const columns = computed<TableColumn[]>(() => [
  { id: 'number', label: t('billing.invoices.number'), primary: true },
  { id: 'issued_at', label: t('billing.invoice.issued'), class: 'text-muted' },
  { id: 'status', label: t('billing.invoices.status') },
  { id: 'total', label: t('billing.invoice.total'), numeric: true },
  { id: 'amount_due', label: t('billing.invoice.amountDue'), numeric: true },
])

// the open invoice: from the list when it is there, otherwise fetched (a link from an email, an older invoice)
const openId = computed(() => (typeof route.query.invoice === 'string' ? route.query.invoice : null))
const detail = ref<Invoice | null>(null)
const detailFailed = ref(false)
watch([openId, rows], async ([id]) => {
  if (!id) return void (detail.value = null)
  if (detail.value?.id === id) return
  const hit = rows.value.find((r) => r.id === id)
  detailFailed.value = false
  if (hit) return void (detail.value = hit)
  try {
    const res = await call(useApi().GET('/billing/invoices/{invoice}', { params: { ...inWorkspace(), path: { invoice: id } } }))
    if (openId.value === id) detail.value = res.data
  } catch {
    if (openId.value === id) detailFailed.value = true
  }
}, { immediate: true })
const open = computed({
  get: () => openId.value !== null,
  set: (v) => { if (!v) void router.replace({ query: { ...route.query, invoice: undefined } }) },
})
</script>

<template>
  <UiCard id="invoices" :title="t('billing.invoices.title')" flush>
    <div class="max-md:p-4">
      <UiTable
        :caption="t('billing.invoices.title')" :columns="columns" :rows="rows" stack :stack-below="560" class="md:rounded-none md:border-0"
        :loading="loading" :error="failed" :skeleton-rows="3"
        :row-to="(i) => ({ path: '/settings/billing', query: { invoice: i.id } })" :row-label="(i) => i.number"
        :loaded="rows.length" :has-more="!!cursor" :loading-more="more" @load-more="cursor && load(cursor)"
      >
        <template #cell-number="{ row }"><bdi dir="ltr">{{ row.number }}</bdi></template>
        <template #cell-issued_at="{ row }">{{ formatDate(row.issued_at, locale) }}</template>
        <template #cell-status="{ row }"><UiBadge :tone="invoiceTone(row.status)">{{ t(`billing.invoice.status.${row.status}`) }}</UiBadge></template>
        <template #cell-total="{ row }"><bdi>{{ money(row.total, locale, row.currency) }}</bdi></template>
        <template #cell-amount_due="{ row }"><bdi>{{ money(row.amount_due, locale, row.currency) }}</bdi></template>
        <template #empty><UiEmptyState compact icon="orders" :title="t('billing.invoices.empty.title')" :body="t('billing.invoices.empty.body')" /></template>
        <template #error><UiErrorState compact :message="t('billing.invoices.failed')" @retry="load()" /></template>
      </UiTable>
    </div>

    <UiModal v-model="open" :title="detail ? t('billing.invoice.title', { number: detail.number }) : t('billing.invoices.one')" size="lg">
      <BillingInvoiceDetail v-if="detail" :invoice="detail" :can-pay="props.canManage" :print-to="`/settings/billing/invoice-print?invoice=${detail.id}`" />
      <UiErrorState v-else-if="detailFailed" compact no-retry :message="t('billing.invoice.notFound')" />
      <div v-else aria-busy="true"><UiSkeleton class="h-5 w-40" /><UiSkeleton class="mt-4 h-40 w-full" /></div>
    </UiModal>
  </UiCard>
</template>
