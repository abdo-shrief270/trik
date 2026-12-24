<script setup lang="ts">
import { idempotencyKeeper } from '../../../inbox/utils/templates'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { Fact } from '../../components/CampaignFacts.vue'
import { campaignError } from '../../utils/campaigns'
import { importFileProblem, importOutcome, REPORT_ROWS, type ConsentImportReport } from '../../utils/consent'

/**
 * Messaging consent (W33): who can receive marketing, the import of customers who agreed (CSV or text, one number per
 * row; the seller must tick the attestation: Trik records that they hold the proof), what the import did, and the
 * latest changes.
 */
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can, loaded } = usePermissions()
const { summary, marketing, status: summaryStatus, refresh: refreshSummary, allowed } = useConsentSummary()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const mayImport = computed(() => can('contacts.consent.manage'))
useHead({ title: () => `${t('consent.title')} · ${t('brand.name')}` })

const num = (n: number) => formatNumber(n, locale.value)
const parts = computed(() => {
  const m = marketing.value
  const total = summary.value?.total_contacts ?? 0
  if (!m) return []
  return ([['granted', m.granted, 'bg-success'], ['revoked', m.revoked, 'bg-danger'], ['none', m.unknown, 'bg-line-strong']] as const)
    .map(([key, n, color]) => ({ key, n, color, width: total > 0 ? `${(n / total) * 100}%` : '0%' }))
})
const summaryLost = computed(() => summaryStatus.value === 'error' && !summary.value)

// ---- the import -----------------------------------------------------------------------------------------------------
const input = ref<HTMLInputElement | null>(null)
const file = ref<File | null>(null)
const purpose = ref<'marketing' | 'utility'>('marketing')
const attested = ref(false)
const attempted = ref(false)
const uploading = ref(false)
const failure = ref<string | null>(null)
const report = ref<ConsentImportReport | null>(null)
const reported = ref<{ name: string; at: string } | null>(null)
const reportHeading = ref<HTMLElement | null>(null)
const over = ref(false)
const keys = idempotencyKeeper()

const fileProblem = computed(() => importFileProblem(file.value))
const fileError = computed(() => (attempted.value && fileProblem.value ? t(`consent.import.file.${fileProblem.value}`) : undefined))
const attestError = computed(() => (attempted.value && !attested.value ? t('consent.import.attestRequired') : undefined))
const sizeLabel = (bytes: number) => t('consent.import.file.kb', { n: num(Math.max(1, Math.round(bytes / 1024))) })

function take(f: File | null) {
  file.value = f
  failure.value = null
}
function clearFile() {
  file.value = null
  if (input.value) input.value.value = ''
}
function drop(e: DragEvent) {
  over.value = false
  take(e.dataTransfer?.files[0] ?? null)
}
// another workspace has its own customers: nothing of this one's file or report stays
watch(() => session.workspaceId, () => { clearFile(); report.value = null; attested.value = false; attempted.value = false; failure.value = null })

async function submit() {
  attempted.value = true
  failure.value = null
  const f = file.value
  if (!f || fileProblem.value || !attested.value || uploading.value) return
  uploading.value = true
  const workspace = session.workspaceId
  try {
    // the same file and purpose keep the same key: "Try again" replays the first answer instead of importing twice
    const key = keys.keyFor({ name: f.name, size: f.size, modified: f.lastModified, purpose: purpose.value })
    const res = await call(useApi().POST('/contacts/consent/imports', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } },
      // multipart: the generated type describes the form's fields; the browser sets the boundary
      body: { file: f as unknown as string, purpose: purpose.value, attested: true },
      bodySerializer: (b) => {
        const form = new FormData()
        form.append('file', b.file as unknown as Blob, f.name)
        form.append('purpose', b.purpose ?? 'marketing')
        form.append('attested', '1')
        return form
      },
    }))
    if (session.workspaceId !== workspace) return // its report belongs to the workspace that was left
    report.value = res.data
    reported.value = { name: f.name, at: new Date().toISOString() }
    keys.reset()
    toast.success(t(`consent.import.toast.${importOutcome(res.data)}`, { n: num(res.data.granted) }, res.data.granted))
    attempted.value = false
    attested.value = false
    clearFile()
    void refreshSummary()
    await nextTick()
    reportHeading.value?.focus()
  } catch (e) {
    if (e instanceof ApiError) {
      const err = campaignError(e.problem)
      failure.value = t(err.key, err.params ?? {})
    } else failure.value = t('errors.generic')
  } finally {
    uploading.value = false
  }
}

const reportRows = computed<Fact[]>(() => (report.value ? REPORT_ROWS.map((r) => ({ key: r.id, label: t(`consent.import.report.${r.id}`), value: num(report.value![r.id]), tone: report.value![r.id] > 0 ? r.tone : 'default' })) : []))
const errorColumns = computed<TableColumn[]>(() => [
  { id: 'line', label: t('consent.import.errors.line'), numeric: true, align: 'start', primary: true },
  { id: 'value', label: t('consent.import.errors.value') },
  { id: 'reason', label: t('consent.import.errors.reason') },
])
</script>

<template>
  <UiFrame :aside-label="t('consent.about.title')">
    <template #side><CampaignSide current="consent" /></template>
    <template #topbar>
      <CampaignCrumb :title="t('consent.title')" />
      <a :href="helpUrl('campaign-consent', locale)" target="_blank" rel="noopener" class="relative ms-auto inline-flex items-center gap-1.5 text-caption text-indigo hit-44 hover:underline">
        <UiIcon name="book" :size="14" /><span class="max-md:sr-only">{{ t('campaigns.empty.guide') }}</span><span class="sr-only">{{ t('ui.newTab') }}</span>
      </a>
    </template>

    <div v-if="loaded && !allowed && !mayImport" class="px-gutter py-4"><UiProblemState kind="permission" :title="t('consent.import.noPermission.title')" :body="t('consent.import.noPermission.body')" /></div>
    <div v-else class="flex flex-col gap-4 px-gutter py-4">
      <section v-if="allowed" class="rounded-card border border-line bg-surface p-4" aria-labelledby="consent-who" :aria-busy="!summary && !summaryLost">
        <header class="flex flex-wrap items-baseline justify-between gap-3">
          <h2 id="consent-who" class="text-title font-semibold">{{ t('consent.who.title') }}</h2>
          <p v-if="summary" class="text-caption text-muted">{{ t('campaigns.customers', { n: num(summary.total_contacts) }, summary.total_contacts) }}</p>
        </header>
        <UiErrorState v-if="summaryLost" compact class="mt-2" :message="t('consent.loadFailed')" @retry="refreshSummary" />
        <UiSkeletonRows v-else-if="!marketing" class="mt-3" shape="lines" :rows="3" />
        <template v-else>
          <div class="mt-3 flex h-2.5 gap-0.5 overflow-hidden rounded-pill bg-surface-sunken" aria-hidden="true"><span v-for="p in parts" :key="p.key" :class="p.color" :style="{ width: p.width }" /></div>
          <dl class="mt-3 grid gap-x-4 gap-y-3 md:grid-cols-3">
            <div v-for="p in parts" :key="p.key" class="max-md:flex max-md:items-start max-md:justify-between max-md:gap-4">
              <dt class="min-w-0">
                <span class="flex items-center gap-2 text-soft"><span class="size-2 shrink-0 rounded-pill" :class="p.color" aria-hidden="true" />{{ t(`consent.status.${p.key}`) }}</span>
                <span class="block text-caption text-muted md:hidden">{{ t(`consent.who.${p.key}`) }}</span>
              </dt>
              <dd><strong class="text-title font-semibold">{{ num(p.n) }}</strong><span class="block text-caption text-muted max-md:hidden">{{ t(`consent.who.${p.key}`) }}</span></dd>
            </div>
          </dl>
        </template>
      </section>

      <!-- The result of the last import, above the form so it is seen at once -->
      <section v-if="report" class="rounded-card border border-line bg-surface p-4">
        <header class="flex flex-wrap items-baseline gap-x-2.5">
          <h2 ref="reportHeading" tabindex="-1" class="text-title font-semibold outline-none">{{ t('consent.import.report.title') }}</h2>
          <p v-if="reported" class="min-w-0 truncate text-caption text-muted"><bdi>{{ reported.name }}</bdi> · {{ formatTime(reported.at, locale) }}</p>
        </header>
        <UiAlert tone="success" class="mt-2.5">{{ t('consent.import.report.summary', { rows: num(report.rows), accepted: num(report.accepted) }, report.accepted) }}</UiAlert>
        <CampaignFacts class="mt-1" :rows="reportRows" />
        <p v-if="report.opted_out > 0" class="mt-2 text-caption text-muted">{{ t('consent.import.report.optedOutNote') }}</p>
        <template v-if="report.errors.length">
          <h3 class="mt-4 mb-2 font-semibold">{{ t('consent.import.errors.title') }}</h3>
          <UiTable :caption="t('consent.import.errors.title')" :columns="errorColumns" :rows="report.errors" :row-key="(r) => `${r.line}`" stack density="compact">
            <template #cell-line="{ row }">{{ t('consent.import.errors.lineN', { n: num(row.line) }) }}</template>
            <template #cell-value="{ row }"><bdi class="break-all" dir="ltr">{{ row.value || '—' }}</bdi></template>
            <template #cell-reason="{ row }">{{ t(`consent.import.errors.${row.reason}`) }}</template>
          </UiTable>
          <p v-if="report.rejected > report.errors.length" class="mt-2 text-caption text-muted">{{ t('consent.import.errors.more', { n: num(report.errors.length) }) }}</p>
        </template>
        <div class="mt-4 flex flex-wrap gap-2">
          <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" size="sm"><UiIcon name="plus" :size="14" />{{ t('campaigns.new') }}</UiButton>
          <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
        </div>
      </section>

      <form v-if="mayImport" class="rounded-card border border-line bg-surface" novalidate @submit.prevent="submit">
        <div class="p-4">
          <h2 class="text-title font-semibold">{{ report ? t('consent.import.another') : t('consent.import.title') }}</h2>
          <p class="text-caption text-muted">{{ t('consent.import.sub') }}</p>
          <UiField v-slot="{ id, describedBy, invalid }" class="mt-3" :label="t('consent.import.file.label')" :hint="t('consent.import.file.hint')" :error="fileError">
            <input :id="id" ref="input" type="file" accept=".csv,.txt,text/csv,text/plain" class="sr-only" :aria-describedby="describedBy" :aria-invalid="invalid" @change="take(input?.files?.[0] ?? null)">
            <div
              class="flex flex-wrap items-center gap-3 rounded-card border border-dashed px-3.5 py-3" :class="fileError ? 'border-danger' : over ? 'border-indigo bg-surface-selected' : 'border-line-strong bg-surface-page'"
              @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop"
            >
              <UiIcon name="note" :size="18" :class="file ? 'text-success' : 'text-muted'" />
              <p class="min-w-0 flex-1">
                <template v-if="file"><bdi class="block font-semibold break-all">{{ file.name }}</bdi><span class="text-caption text-muted">{{ sizeLabel(file.size) }}</span></template>
                <span v-else class="text-muted">{{ t(tablet ? 'consent.import.file.drop' : 'consent.import.file.none') }}</span>
              </p>
              <UiButton variant="secondary" size="sm" class="max-md:w-full" @click="input?.click()"><UiIcon name="upload" :size="14" />{{ t(file ? 'consent.import.file.change' : 'consent.import.file.choose') }}</UiButton>
            </div>
          </UiField>
          <div class="mt-3 max-w-sm">
            <UiSelect
              v-model="purpose" :label="t('consent.import.purpose')" :hint="t(`consent.import.purposeHint.${purpose}`)"
              :options="[{ value: 'marketing', label: t('consent.purpose.marketing') }, { value: 'utility', label: t('consent.purpose.utility') }]"
            />
          </div>
          <div class="mt-4 rounded-card border px-3.5 py-3" :class="attestError ? 'border-danger bg-danger-bg' : 'border-line bg-surface-page'">
            <UiCheckbox v-model="attested" :label="t('consent.attest')" :description="t('consent.attestHint')" :error="attestError" />
          </div>
          <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
        </div>
        <footer class="flex items-center justify-end gap-2 border-t border-line px-4 py-3 max-md:[&>*]:flex-1">
          <UiButton to="/campaigns" variant="secondary">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" :loading="uploading" :disabled="session.suspended">{{ failure ? t('consent.import.retry') : t('consent.import.submit') }}</UiButton>
        </footer>
      </form>
      <UiAlert v-else-if="loaded" tone="info" :title="t('consent.import.noPermission.title')">{{ t('consent.import.noPermission.body') }}</UiAlert>

      <ConsentAbout v-if="!tablet" :recent="summary?.recent ?? []" />
    </div>

    <template v-if="tablet" #aside><div class="p-3.5"><ConsentAbout :recent="summary?.recent ?? []" /></div></template>
  </UiFrame>
</template>
