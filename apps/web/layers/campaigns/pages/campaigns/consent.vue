<script setup lang="ts">
import { idempotencyKeeper } from '../../../inbox/utils/templates'
import { campaignError } from '../../utils/campaigns'
import { importFileProblem, importOutcome, REPORT_ROWS, type ConsentImportReport } from '../../utils/consent'
import type { TableColumn } from '../../../ui/components/UiTable.vue'

/**
 * Import the phone numbers of customers who agreed to receive messages (CSV or text, one number per row). The
 * seller must tick the attestation: Trik records that they hold the proof. Then the report of what the import did.
 */
const { t, locale } = useI18n()
const toast = useToast()
const { can, loaded } = usePermissions()
useHead({ title: () => `${t('consent.import.title')} · ${t('brand.name')}` })

const input = ref<HTMLInputElement | null>(null)
const file = ref<File | null>(null)
const purpose = ref<'marketing' | 'utility'>('marketing')
const attested = ref(false)
const attempted = ref(false)
const uploading = ref(false)
const failure = ref<string | null>(null)
const unavailable = ref(false)
const report = ref<ConsentImportReport | null>(null)
const reportHeading = ref<HTMLElement | null>(null)
const keys = idempotencyKeeper()

const fileProblem = computed(() => importFileProblem(file.value))
const fileError = computed(() => (attempted.value && fileProblem.value ? t(`consent.import.file.${fileProblem.value}`) : undefined))
const attestError = computed(() => (attempted.value && !attested.value ? t('consent.import.attestRequired') : undefined))
const num = (n: number) => formatNumber(n, locale.value)
const sizeLabel = (bytes: number) => t('consent.import.file.kb', { n: num(Math.max(1, Math.round(bytes / 1024))) })

function pick(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  failure.value = null
}
function clearFile() {
  file.value = null
  if (input.value) input.value.value = ''
}

async function submit() {
  attempted.value = true
  failure.value = null
  const f = file.value
  if (!f || fileProblem.value || !attested.value || uploading.value) return
  uploading.value = true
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
    report.value = res.data
    keys.reset()
    toast.success(t(`consent.import.toast.${importOutcome(res.data)}`, { n: num(res.data.granted) }))
    attempted.value = false
    attested.value = false
    clearFile()
    await nextTick()
    reportHeading.value?.focus()
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) unavailable.value = true
    else if (e instanceof ApiError) {
      const err = campaignError(e.problem)
      failure.value = t(err.key, err.params ?? {})
    } else failure.value = t('errors.generic')
  } finally {
    uploading.value = false
  }
}

const errorColumns = computed<TableColumn[]>(() => [
  { id: 'line', label: t('consent.import.errors.line'), numeric: true, align: 'start', primary: true },
  { id: 'value', label: t('consent.import.errors.value') },
  { id: 'reason', label: t('consent.import.errors.reason') },
])
</script>

<template>
  <UiPage width="form">
    <UiPageHeader :title="t('consent.import.title')" :subtitle="t('consent.import.sub')" back-to="/campaigns" :back-label="t('nav.campaigns')" :help-href="helpUrl('campaign-consent', locale)" />

    <UiCard v-if="unavailable">
      <UiEmptyState icon="megaphone" :title="t('campaigns.unavailable.title')" :body="t('campaigns.unavailable.body')">
        <UiButton to="/support" variant="secondary" size="sm">{{ t('campaigns.unavailable.contact') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <UiCard v-else-if="loaded && !can('contacts.consent.manage')">
      <UiEmptyState icon="upload" :title="t('consent.import.noPermission.title')" :body="t('consent.import.noPermission.body')" />
    </UiCard>

    <template v-else>
      <!-- The result of the last import, above the form so it is seen at once -->
      <UiCard v-if="report" class="mb-4">
        <h2 ref="reportHeading" tabindex="-1" class="text-title font-bold outline-none">{{ t('consent.import.report.title') }}</h2>
        <p class="mt-1 text-body text-muted">{{ t('consent.import.report.summary', { rows: num(report.rows), accepted: num(report.accepted) }) }}</p>
        <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
          <div
            v-for="r in REPORT_ROWS"
            :key="r.id"
            class="rounded-control px-3 py-3"
            :class="report[r.id] > 0 && r.tone === 'success' ? 'bg-success-bg text-success' : report[r.id] > 0 && r.tone === 'danger' ? 'bg-danger-bg text-danger' : report[r.id] > 0 && r.tone === 'warning' ? 'bg-warning-bg text-warning' : 'bg-surface-sunken'"
          >
            <dd class="font-display text-h2 font-bold tabular-nums">{{ num(report[r.id]) }}</dd>
            <dt class="text-caption">{{ t(`consent.import.report.${r.id}`) }}</dt>
          </div>
        </dl>
        <p v-if="report.opted_out > 0" class="mt-3 flex items-start gap-2 text-caption text-muted"><UiIcon name="info" :size="16" class="mt-0.5 shrink-0" />{{ t('consent.import.report.optedOutNote') }}</p>

        <template v-if="report.errors.length">
          <h3 class="mt-5 mb-2 text-sm font-semibold">{{ t('consent.import.errors.title') }}</h3>
          <UiTable :caption="t('consent.import.errors.title')" :columns="errorColumns" :rows="report.errors" :row-key="(r) => `${r.line}`" stack density="compact">
            <template #cell-line="{ row }">{{ t('consent.import.errors.lineN', { n: num(row.line) }) }}</template>
            <template #cell-value="{ row }"><bdi class="break-all" dir="ltr">{{ row.value || '—' }}</bdi></template>
            <template #cell-reason="{ row }">{{ t(`consent.import.errors.${row.reason}`) }}</template>
          </UiTable>
          <p v-if="report.rejected > report.errors.length" class="mt-2 text-caption text-muted">{{ t('consent.import.errors.more', { n: num(report.errors.length) }) }}</p>
        </template>
        <div class="mt-5 flex flex-wrap gap-3">
          <UiButton v-if="can('campaigns.campaigns.create')" to="/campaigns/new" size="sm"><UiIcon name="plus" :size="16" />{{ t('campaigns.new') }}</UiButton>
          <UiButton to="/campaigns" variant="secondary" size="sm">{{ t('campaigns.backToList') }}</UiButton>
        </div>
      </UiCard>

      <form novalidate @submit.prevent="submit">
        <UiCard :title="report ? t('consent.import.another') : t('consent.import.fileTitle')" :description="t('consent.import.fileSub')">
          <UiField v-slot="{ id, describedBy, invalid }" :label="t('consent.import.file.label')" :hint="t('consent.import.file.hint')" :error="fileError">
            <input :id="id" ref="input" type="file" accept=".csv,.txt,text/csv,text/plain" class="sr-only" :aria-describedby="describedBy" :aria-invalid="invalid" @change="pick">
            <div class="flex flex-wrap items-center gap-3 rounded-control border border-dashed px-4 py-4" :class="fileError ? 'border-danger' : 'border-line-strong'">
              <UiButton variant="secondary" size="sm" @click="input?.click()"><UiIcon name="upload" :size="16" />{{ t(file ? 'consent.import.file.change' : 'consent.import.file.choose') }}</UiButton>
              <p v-if="file" class="min-w-0 flex-1 text-body"><bdi class="break-all font-semibold">{{ file.name }}</bdi> <span class="text-caption text-muted">{{ sizeLabel(file.size) }}</span></p>
              <p v-else class="text-body text-muted">{{ t('consent.import.file.none') }}</p>
            </div>
          </UiField>

          <div class="mt-4 max-w-sm">
            <UiSelect
              v-model="purpose"
              :label="t('consent.import.purpose')"
              :hint="t(`consent.import.purposeHint.${purpose}`)"
              :options="[{ value: 'marketing', label: t('consent.purpose.marketing') }, { value: 'utility', label: t('consent.purpose.utility') }]"
            />
          </div>

          <div class="mt-5 rounded-control border px-4 py-3" :class="attestError ? 'border-danger bg-danger-bg/40' : 'border-line bg-surface-sunken'">
            <UiCheckbox v-model="attested" :label="t('consent.attest')" :description="t('consent.attestHint')" :error="attestError" />
          </div>

          <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
          <template #footer>
            <div class="flex flex-wrap items-center justify-end gap-3">
              <UiButton to="/campaigns" variant="ghost">{{ t('ui.cancel') }}</UiButton>
              <UiButton type="submit" :loading="uploading">{{ failure ? t('consent.import.retry') : t('consent.import.submit') }}</UiButton>
            </div>
          </template>
        </UiCard>
      </form>

      <UiCard class="mt-4" :title="t('consent.import.rules.title')">
        <ul class="list-disc space-y-1.5 ps-5 text-body text-muted">
          <li>{{ t('consent.import.rules.format') }}</li>
          <li>{{ t('consent.import.rules.normalised') }}</li>
          <li>{{ t('consent.import.rules.optedOut') }}</li>
          <li>{{ t('consent.import.rules.repeat') }}</li>
        </ul>
      </UiCard>
    </template>
  </UiPage>
</template>
