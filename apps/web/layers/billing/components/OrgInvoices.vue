<script setup lang="ts">
import type { SettingsColumn } from '../../settings/utils/phoneTable'
import { invoiceTone, money, payable, type Invoice } from '../utils/billing'

/** S6: the invoices of every workspace of the organisation (#371), for its owners and its billing role. */
type OrgInvoice = Invoice & { workspace: { id: string; name: string | null } }
const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const when = useWhen()
const toast = useToast()
const session = useSessionStore()
const invoices = ref<OrgInvoice[]>([])
const before = ref<string | null>(null)
const state = ref<'loading' | 'ok' | 'failed'>('loading')
const more = ref(false)
async function load(next?: string) {
  if (next) more.value = true
  else state.value = 'loading'
  try {
    const res = await call(useApi().GET('/organization/billing/invoices', { params: { header: { 'X-Organization-Id': props.org }, query: { per_page: 20, ...(next ? { before: next } : {}) } } }))
    invoices.value = next ? [...invoices.value, ...res.data] : res.data
    before.value = res.meta?.next_before ?? null
    state.value = 'ok'
  } catch {
    if (next) toast.error(t('billing.invoices.failed'))
    else state.value = 'failed'
  } finally {
    more.value = false
  }
}
watch(() => props.org, () => load(), { immediate: true })
const columns = computed<SettingsColumn[]>(() => [
  { id: 'number', label: t('billing.invoices.number'), primary: true },
  { id: 'workspace', label: t('settingsUi.org.brand') },
  { id: 'issued_at', label: t('billing.invoice.issued'), class: 'whitespace-nowrap' },
  { id: 'status', phone: 'end', label: t('billing.invoices.status') },
  { id: 'total', phone: 'line', phoneLabel: true, label: t('billing.invoice.total'), numeric: true },
  { id: 'amount_due', phone: 'line', phoneLabel: true, label: t('billing.invoice.amountDue'), numeric: true },
  { id: 'open', phone: 'foot', label: t('billing.invoice.view'), hideLabel: true, align: 'end', class: 'w-px whitespace-nowrap' },
])
const shown = ref<OrgInvoice | null>(null)
const open = computed({ get: () => shown.value !== null, set: (v) => { if (!v) shown.value = null } })
/** Paying is the workspace's own page: switch to it, with its invoice open. */
const isMine = (row: OrgInvoice) => session.workspaces.some((w) => w.id === row.workspace.id && w.role === 'owner')
const mayLeave = useWorkspaceLeave()
async function pay(row: OrgInvoice) {
  if (!(await mayLeave())) return
  session.selectWorkspace(row.workspace.id)
  await nextTick() // the drafts let go before the page is left
  void navigateTo(`/settings/billing?invoice=${row.id}`)
}
</script>

<template>
  <SettingsCard id="invoices" :title="t('settingsUi.org.invoices')">
    <SettingsTable :caption="t('settingsUi.org.invoices')" :columns="columns" :rows="invoices" :stack-below="700" :loading="state === 'loading'" :error="state === 'failed'" :skeleton-rows="3" :loaded="before ? invoices.length : undefined" :has-more="!!before" :loading-more="more" @load-more="before && load(before)">
      <template #cell-number="{ row }"><bdi dir="ltr" class="font-medium">{{ row.number }}</bdi></template>
      <template #cell-workspace="{ row }"><bdi>{{ row.workspace.name ?? '—' }}</bdi></template>
      <template #cell-issued_at="{ row }">{{ when(row.issued_at) }}</template>
      <template #cell-status="{ row }"><UiChip :tone="CHIP[invoiceTone(row.status)] ?? 'mute'">{{ t(`billing.invoice.status.${row.status}`) }}</UiChip></template>
      <template #cell-total="{ row }"><bdi>{{ money(row.total, locale, row.currency) }}</bdi></template>
      <template #cell-amount_due="{ row }"><bdi>{{ money(row.amount_due, locale, row.currency) }}</bdi></template>
      <template #cell-open="{ row }">
        <span class="inline-flex gap-1">
          <UiButton v-if="payable(row) && isMine(row)" size="sm" @click="pay(row)">{{ t('billing.invoice.pay') }}</UiButton>
          <UiButton size="sm" variant="secondary" :aria-label="`${t('billing.invoice.view')} · ${row.number}`" @click="shown = row">{{ t('billing.invoice.view') }}</UiButton>
        </span>
      </template>
      <template #empty><UiEmptyState compact icon="orders" :title="t('billing.invoices.empty.title')" :body="t('billing.invoices.empty.body')" /></template>
      <template #error><UiErrorState compact :message="t('billing.invoices.failed')" @retry="load()" /></template>
    </SettingsTable>
    <UiModal v-model="open" :title="shown ? t('billing.invoice.title', { number: shown.number }) : ''" size="lg">
      <BillingInvoiceDetail v-if="shown" :invoice="shown" :workspace-name="shown.workspace.name" :print-to="`/settings/billing/invoice-print?invoice=${shown.id}&org=${org}`" />
    </UiModal>
  </SettingsCard>
</template>
