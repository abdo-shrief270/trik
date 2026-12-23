<script setup lang="ts">
import type { components } from '~/types/api'
import type { SettingsColumn } from '../utils/phoneTable'
import type { DateRange } from '../../ui/utils/daterange'
import { statusTone, type OrgWorkspace } from '../../billing/utils/billing'
import { brandRows, dueTotals } from '../utils/organisation'

/** S6: every workspace of the organisation side by side (#372, #371): plan, orders, results, message cost, what it owes. */
const props = defineProps<{ billing: OrgWorkspace[] | null; mayReport: boolean }>()
const { t, te, locale } = useI18n()
const { mine, params } = useOrganisation()
const session = useSessionStore()
const { timeZone } = useWorkspaceSettings()
const { busy, run } = useSettingsAction()

type Report = components['schemas']['OrganizationBrandsReport']
const range = ref<DateRange | null>(null)
const query = computed(() => ({ ...(range.value ? { from: range.value.from, to: range.value.to } : {}), timezone: timeZone.value }))
const { data: report, error, refresh } = useAsyncData(() => `org-brands:${mine.value?.id}`, async (): Promise<Report | null> =>
  props.mayReport && mine.value?.id ? (await call(useApi().GET('/organization/reports/brands', { params: { ...params(), query: query.value } }))).data : null, { watch: [() => mine.value?.id, () => props.mayReport, query] })
// the server's default days become the picker's, once
watch(report, (r) => { if (!range.value && r?.from && r.to) range.value = { from: r.from, to: r.to } })

const rows = computed(() => brandRows(mine.value?.workspaces ?? [], props.billing ?? [], report.value?.brands ?? []))
const n = (v: number | undefined) => (v === undefined ? '—' : formatNumber(v, locale.value))
const pct = (v: number | null | undefined) => (v == null ? '—' : formatPercent(v, locale.value, 0))
const usd = (micros: number | undefined) => (micros === undefined ? '—' : formatMoney({ amount: Math.round(micros / 10_000), currency: 'USD' }, locale.value))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'name', label: t('settingsUi.org.brand'), primary: true },
  ...(props.billing ? [{ id: 'plan', phone: 'block' as const, label: t('billing.plan.title') }, { id: 'usage', label: t('billing.usage.title'), numeric: true }] : []),
  ...(report.value ? [
    { id: 'placed', label: t('settingsUi.org.orders'), numeric: true }, { id: 'confirmed', label: t('settingsUi.org.confirmed'), numeric: true },
    { id: 'delivered', label: t('settingsUi.org.delivered'), numeric: true }, { id: 'cost', label: t('settingsUi.org.cost'), numeric: true },
  ] : []),
  ...(props.billing ? [{ id: 'due', label: t('billing.invoice.amountDue'), numeric: true }] : []),
  { id: 'open', label: t('settingsUi.open'), hideLabel: true, align: 'end' as const, class: 'w-px' },
])
const due = computed(() => dueTotals(props.billing ?? []).filter((d) => d.amount > 0).map((d) => formatMoney(d, locale.value)).join(' + ') || formatMoney({ amount: 0, currency: 'EGP' }, locale.value))

const mayLeave = useWorkspaceLeave()
async function open(id: string) {
  if (!(await mayLeave())) return
  session.selectWorkspace(id)
  await nextTick() // the drafts let go before the page is left
  await navigateTo('/')
  void refreshNuxtData()
}
const exportCsv = () => run('csv', async () => {
  const q = new URLSearchParams(query.value)
  const file = await billingFile(`/organization/reports/brands.csv?${q}`, 'text/csv', params().header)
  saveBlob(await file.blob(), `trik-brands-${range.value ? `${range.value.from}-${range.value.to}` : todayIn(timeZone.value)}.csv`)
})
</script>

<template>
  <SettingsCard id="brands" :title="t('settingsUi.org.brands')" :description="t('settingsUi.org.brandsSub', { name: mine?.name ?? '' })">
    <template v-if="mayReport" #actions>
      <UiDateRange v-model="range" :label="t('settingsUi.org.period')" :today="todayIn(timeZone)" :max="todayIn(timeZone)" />
      <UiButton size="sm" variant="secondary" :loading="busy === 'csv'" @click="exportCsv"><UiIcon name="download" :size="14" />{{ t('settingsUi.exportCsv') }}</UiButton>
    </template>
    <UiAlert v-if="error" tone="danger" class="m-3">{{ t('settingsUi.org.reportFailed') }}<template #action><UiButton size="sm" variant="secondary" @click="refresh()">{{ t('ui.error.retry') }}</UiButton></template></UiAlert>
    <SettingsTable :caption="t('settingsUi.org.brands')" :columns="columns" :rows="rows" :stack-below="860">
      <template #cell-name="{ row }">
        <span class="flex min-w-0 items-center gap-2.5">
          <UiAvatar :id="row.id" :name="row.name || '?'" size="xs" square />
          <span class="min-w-0"><bdi class="block font-medium">{{ row.name }}</bdi><span class="block text-caption font-normal text-muted">{{ row.id === session.workspaceId ? t('organisation.current') : row.role && te(`roles.${row.role}`) ? t(`roles.${row.role}`) : t('settingsUi.org.notMember') }}</span></span>
        </span>
      </template>
      <template #cell-plan="{ row }">
        <span class="inline-flex flex-wrap items-center gap-1.5">
          <template v-if="row.billing?.status"><UiChip :tone="CHIP[statusTone(row.billing.status)] ?? 'mute'">{{ t(`billing.statusName.${row.billing.status}`) }}</UiChip><bdi>{{ row.billing.plan }}</bdi></template>
          <span v-else class="text-muted">{{ t('billing.org.notStarted') }}</span>
          <UiChip v-if="row.billing?.access === 'limited'" tone="warn">{{ t('billing.org.limited') }}</UiChip>
        </span>
      </template>
      <template #cell-usage="{ row }">{{ row.billing?.usage ? t('settingsUi.team.of', { n: n(row.billing.usage.used), all: n(row.billing.usage.included) }) : '—' }}</template>
      <template #cell-placed="{ row }">{{ n(row.report?.stages?.placed) }}</template>
      <template #cell-confirmed="{ row }">{{ pct(row.report?.rates?.confirmed) }}</template>
      <template #cell-delivered="{ row }">{{ pct(row.report?.rates?.delivered) }}</template>
      <template #cell-cost="{ row }"><bdi>{{ usd(row.report?.message_costs?.cost_micros) }}</bdi></template>
      <template #cell-due="{ row }"><bdi :class="row.billing?.amount_due ? 'font-semibold' : ''">{{ row.billing ? formatMoney({ amount: row.billing.amount_due, currency: row.billing.currency }, locale) : '—' }}</bdi></template>
      <template #cell-open="{ row }"><UiButton v-if="row.role && row.id !== session.workspaceId" size="sm" variant="secondary" :aria-label="t('settingsUi.org.openBrand', { name: row.name })" @click="open(row.id)">{{ t('settingsUi.open') }}</UiButton><span v-else /></template>
    </SettingsTable>
    <div v-if="report?.totals || (billing && billing.length > 1)" class="px-4 py-2.5">
      <p class="mb-1 text-caption font-semibold">{{ t('settingsUi.org.all') }}</p>
      <p class="flex flex-wrap gap-x-5 gap-y-1 text-caption text-muted">
        <template v-if="report?.totals">
          <span>{{ t('settingsUi.org.orders') }} <b class="text-ink">{{ n(report.totals.stages?.placed) }}</b></span><span>{{ t('settingsUi.org.confirmed') }} <b class="text-ink">{{ pct(report.totals.rates?.confirmed) }}</b></span>
          <span>{{ t('settingsUi.org.delivered') }} <b class="text-ink">{{ pct(report.totals.rates?.delivered) }}</b></span><span>{{ t('settingsUi.org.cost') }} <b class="text-ink"><bdi>{{ usd(report.totals.message_costs?.cost_micros) }}</bdi></b></span>
        </template>
        <span v-if="billing">{{ t('billing.invoice.amountDue') }} <b class="text-ink"><bdi>{{ due }}</bdi></b></span>
      </p>
    </div>
    <template #footer>{{ t('settingsUi.org.perBrand') }}<template v-if="report?.hidden"> {{ t('settingsUi.org.hidden', { n: n(report.hidden) }) }}</template></template>
  </SettingsCard>
</template>
