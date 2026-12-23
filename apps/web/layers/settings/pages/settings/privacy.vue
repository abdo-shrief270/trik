<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'
import { RETENTION_KEYS, erasesMore, retentionBody, retentionChoices, retentionForm } from '../../utils/privacy'

/**
 * S27, privacy: requests to share or erase a customer's data (from store platforms and recorded by the seller), how
 * long Trik keeps things (#294), and who at Trik may look (#428). Each part shows to who may see it.
 */
type PrivacyRequest = components['schemas']['PrivacyRequest']
const { t, te, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const { can } = usePermissions()
const { optIn } = useFeatures()
useHead({ title: () => `${t('settingsNav.privacy')} · ${t('brand.name')}` })
// a link from Trik support names its workspace: go to it (only one of the seller's own) before asking what this person may see here
const route = useRoute()
const linked = typeof route.query.workspace === 'string' ? route.query.workspace : null
if (linked && linked !== session.workspaceId && session.workspaces.some((w) => w.id === linked)) session.selectWorkspace(linked)
const show = computed(() => ({ requests: can('compliance.requests.view'), retention: optIn('retention') && can('compliance.retention.view'), support: can('workspace.members.manage') }))

// ---- requests
const { data: requests, status, error, refresh } = useAsyncData(
  () => `privacy:${session.workspaceId}`,
  async () => (show.value.requests ? (await call(useApi().GET('/compliance/requests', { params: inWorkspace() }))).data ?? [] : []),
  { default: () => [] as PrivacyRequest[], watch: [() => session.workspaceId, () => show.value.requests] },
)
const problem = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
const filter = ref('all')
const shown = computed(() => requests.value.filter((r) => filter.value === 'all' || r.status === filter.value))
/** Something to download, or a date to keep to. */
const nextStep = (r: PrivacyRequest) => (r.kind === 'data_request' && r.status === 'done') || (!!r.due_at && r.status !== 'done')
const columns = computed<SettingsColumn[]>(() => [{ id: 'request', label: t('privacyPage.request'), primary: true }, { id: 'received', phoneLabel: true, label: t('privacyPage.received') }, { id: 'status', phone: 'end', label: t('settingsUi.status') }, { id: 'found', label: t('privacyPage.found'), phoneEmpty: (r) => !counts(r as PrivacyRequest).length }, { id: 'file', phone: 'foot', label: t('privacyPage.next'), phoneEmpty: (r) => !nextStep(r as PrivacyRequest) }])
const TONE = { done: 'ok', failed: 'bad', pending: 'info' } as const
const from = (r: PrivacyRequest) => (r.origin === 'shopify' ? 'Shopify' : r.requested_by || r.origin === 'direct' ? t('privacyPage.direct') : r.origin)
const counts = (r: PrivacyRequest) => Object.entries(r.result as Record<string, number>).filter(([k, n]) => n > 0 && te(`privacy.count.${k}`)).map(([k, n]) => t(`privacy.count.${k}`, { n: formatNumber(n, locale.value) }, n))
const day = useWhen()
const { busy, run, message } = useSettingsAction()
const download = (r: PrivacyRequest) => run(r.id, async () => {
  const res = await call(useApi().GET('/compliance/requests/{privacyRequest}/export', { params: { ...inWorkspace(), path: { privacyRequest: r.id } } }))
  const url = URL.createObjectURL(new Blob([JSON.stringify(res.data, null, 2)], { type: 'application/json' }))
  const a = Object.assign(document.createElement('a'), { href: url, download: `trik-data-request-${r.id}.json` })
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}, undefined, (e) => (e instanceof ApiError && e.code === 'export-not-available' ? t('privacy.expired') : message(e)))

// ---- retention
const retention = useAsyncData(() => `retention:${session.workspaceId}:${show.value.retention}`, async () => (show.value.retention ? (await call(useApi().GET('/compliance/retention', { params: inWorkspace() }))).data : null), { watch: [() => session.workspaceId, () => show.value.retention] })
const form = useSettingsDraft(() => (retention.data.value ? { ...retentionForm(retention.data.value) } : null))
const f = form.draft
const mayKeep = computed(() => can('compliance.retention.manage'))
const period = (days: number) => (days % 365 === 0 ? t('privacyPage.years', { n: days / 365 }, days / 365) : dayCount(t, days, locale.value))
const choices = (k: (typeof RETENTION_KEYS)[number]) => [{ value: '', label: t('privacyPage.forever') }, ...retentionChoices(f.value?.[k] ?? '', retention.data.value?.limits.min_days?.[k] ?? retention.data.value?.limits.min_days?.[k.replace('_days', '')], retention.data.value?.limits.max_days).map((d) => ({ value: String(d), label: period(d) }))]
async function save() {
  if (!f.value || !form.base.value) return
  if (erasesMore(form.base.value, f.value) && !(await confirm({ title: t('privacyPage.eraseTitle'), body: t('privacyPage.eraseBody'), confirmLabel: t('privacyPage.eraseConfirm'), tone: 'danger' }))) return
  await run('save', async () => { retention.data.value = (await call(useApi().PUT('/compliance/retention', { params: inWorkspace(), body: retentionBody(form.patch()) }))).data; form.commit({ ...retentionForm(retention.data.value) }) }, t('settingsUi.saved'))
}
const sections = computed(() => [
  ...(show.value.requests ? [{ id: 'requests', label: t('privacyPage.requests'), count: requests.value.length || null }] : []),
  ...(show.value.retention ? [{ id: 'retention', label: t('privacyPage.keep') }] : []),
  ...(show.value.support ? [{ id: 'support', label: t('privacyPage.support') }] : []),
])
const denied = computed(() => (show.value.requests || show.value.retention || show.value.support ? undefined : 'compliance.requests.view'))
</script>

<template>
  <SettingsFrame :subtitle="t('privacyPage.sub')" :permission="denied" :dirty="f && mayKeep ? form.changes.value : undefined" :saving="busy === 'save'" @save="save" @discard="form.reset()">
    <template v-if="sections.length > 1" #tabs><SettingsJump :key="sections.length" :label="t('settingsNav.privacy')" :sections="sections" /></template>
    <SettingsCard v-if="show.requests" id="requests" :title="t('privacy.title')" :description="t('privacyPage.requestsSub')">
      <template v-if="requests.length" #actions><UiSelect v-model="filter" class="w-40" :label="t('settingsUi.status')" hide-label :options="[{ value: 'all', label: t('stockAlerts.all') }, ...(['pending', 'done', 'failed'] as const).map((s) => ({ value: s, label: t(`privacy.status.${s}`) }))]" /></template>
      <SettingsTable :caption="t('privacy.title')" :columns="columns" :rows="shown" :stack-below="600" :loading="status === 'pending' && !requests.length" :error="!!error" :skeleton-rows="3">
        <template #cell-request="{ row }"><span class="font-medium">{{ t(`privacy.kind.${row.kind}`) }}</span><span class="block text-caption font-normal text-muted">{{ from(row) }}<template v-if="row.origin_ref"> · <bdi dir="ltr">{{ row.origin_ref }}</bdi></template></span></template>
        <template #cell-received="{ row }">{{ day(row.created_at) }}</template>
        <template #cell-status="{ row }"><UiChip :tone="row.overdue ? 'bad' : TONE[row.status]">{{ row.overdue ? t('privacyPage.overdue') : t(`privacy.status.${row.status}`) }}</UiChip></template>
        <template #cell-found="{ row }">{{ counts(row).join(' · ') || '—' }}</template>
        <template #cell-file="{ row }">
          <template v-if="row.kind === 'data_request' && row.status === 'done'">
            <UiButton v-if="row.export_available && can('compliance.requests.export')" size="sm" variant="secondary" :loading="busy === row.id" @click="download(row)"><UiIcon name="download" :size="14" />{{ t('privacy.download') }}</UiButton>
            <span class="block text-caption text-muted">{{ row.export_available ? t('privacy.until', { date: day(row.export_expires_at) }) : t('privacy.expired') }}</span>
          </template>
          <span v-else-if="row.due_at && row.status !== 'done'" class="text-caption text-muted">{{ t('privacyPage.due', { date: day(row.due_at) }) }}</span>
          <span v-else>—</span>
        </template>
        <template #empty><UiEmptyState compact icon="shield" :title="t(requests.length ? 'privacyPage.noneMatch' : 'privacy.empty.title')" :body="requests.length ? undefined : t('privacy.empty.body')" /></template>
        <template #error><UiErrorState compact :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" @retry="refresh()" /></template>
      </SettingsTable>
      <template #footer>{{ t('privacyPage.requestsNote') }}</template>
    </SettingsCard>

    <template v-if="show.retention">
      <SettingsCard v-if="f" id="retention" :title="t('privacyPage.keepTitle')" :description="t('privacyPage.keepSub')">
        <SettingsRow v-for="k in RETENTION_KEYS" :key="k" :label="t(`privacyPage.rows.${k}`)" :hint="t(`privacyPage.rows.${k}_hint`)"><UiSelect v-model="f[k]" class="w-full" :label="t(`privacyPage.rows.${k}`)" hide-label :options="choices(k)" :disabled="!mayKeep" /></SettingsRow>
        <template #footer>{{ t('privacyPage.keepNote') }}<template v-if="retention.data.value?.last_run_at"> {{ t('privacyPage.lastRun', { when: day(retention.data.value.last_run_at) }) }}</template></template>
      </SettingsCard>
      <UiErrorState v-else-if="retention.error.value" compact :message="t('errors.generic')" @retry="retention.refresh()" />
      <UiSkeleton v-else class="h-56" />
    </template>
    <SupportAccessSection v-if="show.support" :key="session.workspaceId ?? ''" />
  </SettingsFrame>
</template>
