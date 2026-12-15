<script setup lang="ts">
import { idempotencyKeeper } from '../../../inbox/utils/templates'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { canRunImport, ignoredColumns, importActive, importFileProblem, importOptions, importProgress, importTone, mappingRows, shownPhone, type ImportReport } from '../../utils/customers'

/**
 * Import contacts from a CSV file (#55), in three steps: choose the file, check it (a dry run: which columns Trik
 * recognised, the rows it refuses and why, a preview; nothing is saved), then import. Big files are finished in
 * the background: the list of past imports under the steps shows how they went.
 */
const { t, locale } = useI18n()
const toast = useToast()
const { can, loaded } = usePermissions()
const { enabled } = useFeatures()
const { defs, reload: reloadDefs } = useContactAttributes()
const { timeZone } = useWorkspaceSettings()
useHead({ title: () => `${t('customers.import.title')} · ${t('brand.name')}` })

const mayImport = computed(() => can('contacts.contacts.import'))
const mayOverwrite = computed(() => can('contacts.contacts.update'))
const mayConsent = computed(() => can('contacts.consent.manage') && enabled('campaigns'))

type Step = 'file' | 'check' | 'done'
const STEPS: Step[] = ['file', 'check', 'done']
const step = ref<Step>('file')
const input = ref<HTMLInputElement | null>(null)
const file = ref<File | null>(null)
const attempted = ref(false)
const busy = ref<'check' | 'run' | null>(null)
const failure = ref<string | null>(null)
const unavailable = ref(false)
const checked = ref<ImportReport | null>(null)
const result = ref<ImportReport | null>(null)
const options = reactive({ overwrite: false, consent: false, attested: false })
const optionsTried = ref(false)
const heading = ref<HTMLElement | null>(null)
const keys = idempotencyKeeper()

const fileProblem = computed(() => importFileProblem(file.value))
const fileError = computed(() => (attempted.value && fileProblem.value ? t(`customers.import.file.${fileProblem.value}`) : undefined))
const sent = computed(() => importOptions(options, { update: mayOverwrite.value, consent: mayConsent.value }))
const attestError = computed(() => (optionsTried.value && sent.value.problem === 'attest' ? t('consent.import.attestRequired') : undefined))
const num = (n: number) => formatNumber(n, locale.value)
const sizeLabel = (bytes: number) => t('consent.import.file.kb', { n: num(Math.max(1, Math.round(bytes / 1024))) })

function pick(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  failure.value = null
}
async function go(to: Step) {
  step.value = to
  await nextTick()
  heading.value?.focus()
}
function startOver() {
  file.value = null
  if (input.value) input.value.value = ''
  checked.value = result.value = null
  attempted.value = optionsTried.value = false
  Object.assign(options, { overwrite: false, consent: false, attested: false })
  failure.value = null
  void go('file')
}

async function upload(dryRun: boolean): Promise<ImportReport | null> {
  const f = file.value
  if (!f) return null
  const o = sent.value
  // the same file and choices keep the same key: "Try again" replays the first answer instead of importing twice
  const key = keys.keyFor({ name: f.name, size: f.size, modified: f.lastModified, dryRun, overwrite: o.overwrite, consent: o.marketing_consent })
  try {
    const res = await call(useApi().POST('/contacts/imports', {
      params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } },
      // multipart: the generated type describes the form's fields; the browser sets the boundary
      body: { file: f as unknown as string },
      bodySerializer: () => {
        const form = new FormData()
        form.append('file', f, f.name)
        if (dryRun) form.append('dry_run', '1')
        else {
          if (o.overwrite) form.append('overwrite', '1')
          if (o.marketing_consent) {
            form.append('marketing_consent', '1')
            form.append('attested', '1')
          }
        }
        return form
      },
    }))
    return res.data
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) unavailable.value = true
    else if (e instanceof ApiError && e.code === 'import-too-large') failure.value = t('customers.import.errors.tooManyRows')
    else if (e instanceof ApiError && e.status === 413) failure.value = t('customers.import.file.tooLarge')
    else if (e instanceof ApiError && e.status === 422) failure.value = t('customers.import.errors.unreadable')
    else if (e instanceof ApiError && e.code === 'missing-permission') failure.value = t('customers.import.errors.permission')
    else failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    return null
  }
}
async function check() {
  attempted.value = true
  failure.value = null
  if (fileProblem.value || busy.value) return
  busy.value = 'check'
  const report = await upload(true)
  busy.value = null
  if (!report) return
  checked.value = report
  void reloadDefs()
  await go('check')
}
async function run() {
  optionsTried.value = true
  failure.value = null
  if (!canRunImport(checked.value) || sent.value.problem || busy.value) return
  busy.value = 'run'
  const report = await upload(false)
  busy.value = null
  if (!report) return
  result.value = report
  keys.reset()
  toast.success(t(importActive(report.status) ? 'customers.import.toast.queued' : 'customers.import.toast.done', { n: num(report.created + report.updated) }))
  void loadHistory()
  await go('done')
}

// ---- past imports (the last 20), read again while one is still running ----------------------------------------------
type Past = ImportReport & { created_at?: string | null; finished_at?: string | null; error?: string | null }
const history = ref<Past[] | null>(null)
const historyFailed = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let gone = false
async function loadHistory() {
  clearTimeout(timer)
  if (gone || !mayImport.value) return
  try {
    const list = (await call(useApi().GET('/contacts/imports', { params: inWorkspace() }))).data ?? []
    if (gone) return
    history.value = list
    historyFailed.value = false
    if (history.value.some((i) => importActive(i.status))) timer = setTimeout(loadHistory, 5000)
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) unavailable.value = true
    historyFailed.value = true
  }
}
watch(mayImport, loadHistory, { immediate: true })
onBeforeUnmount(() => { gone = true; clearTimeout(timer) })
/** The queued import of this visit, as the list last saw it (so the result card follows it to "Done"). */
const live = computed<ImportReport | null>(() => {
  const r = result.value
  return (r?.id && history.value?.find((i) => i.id === r.id)) || r
})

const mapping = computed(() => mappingRows(checked.value?.columns, defs.value))
const ignored = computed(() => ignoredColumns(checked.value?.columns))
// keyed by its place in the file: two rows may hold the same phone (#555)
const preview = computed(() => (checked.value?.preview ?? []).slice(0, 5).map((row, i) => ({ ...row, _row: i })))
const cell = (row: Record<string, unknown>, key: string) => (typeof row[key] === 'string' || typeof row[key] === 'number' ? String(row[key]) : '')
const mappingColumns = computed<TableColumn[]>(() => [
  { id: 'field', label: t('customers.import.mapping.field'), primary: true },
  { id: 'header', label: t('customers.import.mapping.header') },
])
const previewColumns = computed<TableColumn[]>(() => [
  { id: 'phone', label: t('contacts.col.phone'), primary: true, class: 'whitespace-nowrap' },
  { id: 'name', label: t('contacts.col.name') },
  { id: 'email', label: t('customers.col.email') },
  { id: 'language', label: t('customers.profile.language') },
])
const errorColumns = computed<TableColumn[]>(() => [
  { id: 'line', label: t('consent.import.errors.line'), primary: true, class: 'whitespace-nowrap' },
  { id: 'value', label: t('consent.import.errors.value') },
  { id: 'reason', label: t('consent.import.errors.reason') },
])
const tiles = (r: ImportReport, ids: ('rows' | 'valid' | 'created' | 'updated' | 'duplicates' | 'rejected')[]) => ids.map((id) => ({ id, n: r[id], tone: r[id] > 0 ? ({ rejected: 'danger', duplicates: 'warning', valid: 'success', created: 'success', updated: 'success', rows: '' } as const)[id] : '' }))
const TILE = { success: 'bg-success-bg text-success', danger: 'bg-danger-bg text-danger', warning: 'bg-warning-bg text-warning', '': 'bg-surface-sunken' } as const
</script>

<template>
  <UiPage width="form">
    <UiPageHeader :title="t('customers.import.title')" :subtitle="t('customers.import.sub')" back-to="/contacts" :back-label="t('nav.contacts')" :help-href="helpUrl('customer-import', locale)" />

    <UiCard v-if="unavailable">
      <UiEmptyState icon="user" :title="t('customers.unavailable.title')" :body="t('customers.unavailable.body')" />
    </UiCard>
    <UiCard v-else-if="loaded && !mayImport">
      <UiEmptyState icon="upload" :title="t('customers.import.noPermission.title')" :body="t('customers.import.noPermission.body')" />
    </UiCard>

    <template v-else>
      <ol class="mb-4 flex flex-wrap items-center gap-x-2 gap-y-2 text-sm" :aria-label="t('customers.import.steps.label')">
        <li v-for="(s, i) in STEPS" :key="s" class="flex items-center gap-2" :aria-current="s === step ? 'step' : undefined">
          <span class="grid size-6 place-items-center rounded-full text-caption font-bold tabular-nums" :class="s === step ? 'bg-indigo text-white' : STEPS.indexOf(step) > i ? 'bg-success-bg text-success' : 'bg-surface-sunken text-muted'">
            <UiIcon v-if="STEPS.indexOf(step) > i" name="check" :size="13" /><template v-else>{{ num(i + 1) }}</template>
          </span>
          <span :class="s === step ? 'font-semibold' : 'text-muted'">{{ t(`customers.import.steps.${s}`) }}</span>
          <UiIcon v-if="i < STEPS.length - 1" name="chevronRight" :size="14" class="text-muted" />
        </li>
      </ol>

      <!-- 1. the file -->
      <form v-if="step === 'file'" novalidate @submit.prevent="check">
        <UiCard>
          <h2 ref="heading" tabindex="-1" class="text-title font-bold outline-none">{{ t('customers.import.fileTitle') }}</h2>
          <p class="mt-1 mb-4 text-body text-muted">{{ t('customers.import.fileSub') }}</p>
          <UiField v-slot="{ id, describedBy, invalid }" :label="t('consent.import.file.label')" :hint="t('customers.import.file.hint')" :error="fileError">
            <input :id="id" ref="input" type="file" accept=".csv,.txt,text/csv,text/plain" class="sr-only" :aria-describedby="describedBy" :aria-invalid="invalid" @change="pick">
            <div class="flex flex-wrap items-center gap-3 rounded-control border border-dashed px-4 py-4" :class="fileError ? 'border-danger' : 'border-line-strong'">
              <UiButton variant="secondary" size="sm" @click="input?.click()"><UiIcon name="upload" :size="16" />{{ t(file ? 'consent.import.file.change' : 'consent.import.file.choose') }}</UiButton>
              <p v-if="file" class="min-w-0 flex-1 text-body"><bdi class="break-all font-semibold">{{ file.name }}</bdi> <span class="text-caption text-muted">{{ sizeLabel(file.size) }}</span></p>
              <p v-else class="text-body text-muted">{{ t('consent.import.file.none') }}</p>
            </div>
          </UiField>
          <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
          <template #footer>
            <div class="flex flex-wrap items-center justify-end gap-3">
              <UiButton to="/contacts" variant="ghost">{{ t('ui.cancel') }}</UiButton>
              <UiButton type="submit" :loading="busy === 'check'">{{ t('customers.import.check') }}</UiButton>
            </div>
          </template>
        </UiCard>
        <UiCard class="mt-4" :title="t('customers.import.rules.title')">
          <ul class="list-disc space-y-1.5 ps-5 text-body text-muted">
            <li>{{ t('customers.import.rules.headers') }}</li>
            <li>{{ t('customers.import.rules.phones') }}</li>
            <li>{{ t('customers.import.rules.existing') }}</li>
            <li>{{ t('customers.import.rules.limits') }}</li>
          </ul>
          <pre dir="ltr" class="mt-4 overflow-x-auto rounded-control bg-surface-sunken px-4 py-3 text-start font-mono text-caption leading-relaxed" tabindex="0" :aria-label="t('customers.import.rules.example')">{{ t('customers.import.rules.sample') }}</pre>
        </UiCard>
      </form>

      <!-- 2. the check (a dry run) -->
      <template v-else-if="step === 'check' && checked">
        <UiCard>
          <h2 ref="heading" tabindex="-1" class="text-title font-bold outline-none">{{ t('customers.import.checkTitle') }}</h2>
          <p class="mt-1 text-body text-muted"><bdi class="font-semibold text-ink">{{ file?.name }}</bdi> · {{ t('customers.import.checkSub') }}</p>
          <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div v-for="s in tiles(checked, ['rows', 'valid', 'duplicates', 'rejected'])" :key="s.id" class="flex flex-col-reverse justify-end rounded-control px-3 py-3" :class="TILE[s.tone]">
              <dd class="font-display text-h2 font-bold tabular-nums">{{ num(s.n) }}</dd>
              <dt class="text-caption">{{ t(`customers.import.count.${s.id}`) }}</dt>
            </div>
          </dl>
          <UiAlert v-if="!checked.valid" tone="danger" class="mt-4" :title="t('customers.import.nothingTitle')">{{ t('customers.import.nothingBody') }}</UiAlert>

          <h3 class="mt-6 mb-2 text-sm font-semibold">{{ t('customers.import.mapping.title') }}</h3>
          <UiTable :caption="t('customers.import.mapping.title')" :columns="mappingColumns" :rows="mapping" row-key="id" stack density="compact" data-mapping>
            <template #cell-field="{ row }"><bdi>{{ row.field === 'attribute' ? row.label : t(`customers.import.mapping.fields.${row.field}`) }}</bdi><UiBadge v-if="row.field === 'attribute'" class="ms-2">{{ t('customers.import.mapping.custom') }}</UiBadge></template>
            <template #cell-header="{ row }">
              <bdi v-if="row.header" class="inline-flex items-center gap-1.5 font-semibold"><UiIcon name="check" :size="14" class="text-success" />{{ row.header }}</bdi>
              <span v-else class="text-muted">{{ t(row.field === 'phone' ? 'customers.import.mapping.firstColumn' : 'customers.import.mapping.notFound') }}</span>
            </template>
          </UiTable>
          <p v-if="ignored.length" class="mt-2 text-caption text-muted">
            {{ t('customers.import.mapping.ignored') }}
            <bdi v-for="c in ignored" :key="c" class="ms-1 inline-block rounded-chip bg-ink/[.06] px-2 py-0.5 font-semibold">{{ c }}</bdi>
          </p>

          <template v-if="preview.length">
            <h3 class="mt-6 mb-2 text-sm font-semibold">{{ t('customers.import.previewTitle') }}</h3>
            <UiTable :caption="t('customers.import.previewTitle')" :columns="previewColumns" :rows="preview" :row-key="(r) => String(r._row)" stack density="compact">
              <template #cell-phone="{ row }"><bdi dir="ltr" class="tabular-nums">{{ shownPhone(cell(row, 'phone'), formatPhone) }}</bdi></template>
              <template #cell-name="{ row }"><bdi>{{ cell(row, 'name') || '—' }}</bdi></template>
              <template #cell-email="{ row }"><bdi dir="ltr" class="break-all">{{ cell(row, 'email') || '—' }}</bdi></template>
              <template #cell-language="{ row }">{{ cell(row, 'language') === 'ar' || cell(row, 'language') === 'en' ? t(`customers.profile.languages.${cell(row, 'language')}`) : '—' }}</template>
            </UiTable>
          </template>

          <template v-if="checked.errors.length">
            <h3 class="mt-6 mb-2 text-sm font-semibold">{{ t('customers.import.errorsTitle') }}</h3>
            <UiTable :caption="t('customers.import.errorsTitle')" :columns="errorColumns" :rows="checked.errors" :row-key="(r) => `${r.line}:${r.column ?? ''}:${r.reason}`" stack density="compact">
              <template #cell-line="{ row }">{{ t('consent.import.errors.lineN', { n: num(row.line) }) }}</template>
              <template #cell-value="{ row }"><bdi class="break-words" dir="auto">{{ row.value || '—' }}</bdi></template>
              <template #cell-reason="{ row }">{{ t(`customers.import.reasons.${row.reason}`) }}<template v-if="row.column">&nbsp;<bdi class="text-muted">({{ row.column }})</bdi></template></template>
            </UiTable>
            <p v-if="checked.rejected > checked.errors.length" class="mt-2 text-caption text-muted">{{ t('consent.import.errors.more', { n: num(checked.errors.length) }) }}</p>
          </template>
        </UiCard>

        <UiCard v-if="checked.valid" class="mt-4" :title="t('customers.import.optionsTitle')">
          <p class="text-body text-muted">{{ t('customers.import.keepNote') }}</p>
          <div v-if="mayOverwrite" class="mt-4">
            <UiCheckbox v-model="options.overwrite" :label="t('customers.import.overwrite')" :description="t('customers.import.overwriteHint')" />
          </div>
          <div v-if="mayConsent" class="mt-4 rounded-control border px-4 py-3" :class="attestError ? 'border-danger bg-danger-bg/40' : 'border-line bg-surface-sunken'">
            <UiCheckbox v-model="options.consent" :label="t('customers.import.consent')" :description="t('customers.import.consentHint')" />
            <div v-if="options.consent" class="mt-3 border-t border-line pt-3">
              <UiCheckbox v-model="options.attested" :label="t('consent.attest')" :description="t('consent.attestHint')" :error="attestError" />
            </div>
          </div>
        </UiCard>

        <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
        <div class="mt-5 flex flex-wrap items-center justify-end gap-3">
          <UiButton variant="ghost" :disabled="!!busy" @click="startOver">{{ t('customers.import.another') }}</UiButton>
          <UiButton v-if="checked.valid" :loading="busy === 'run'" data-run-import @click="run">{{ t('customers.import.run', { n: num(checked.valid) }) }}</UiButton>
        </div>
      </template>

      <!-- 3. the result -->
      <UiCard v-else-if="step === 'done' && live">
        <h2 ref="heading" tabindex="-1" class="text-title font-bold outline-none">{{ t(importActive(live.status) ? 'customers.import.queuedTitle' : live.status === 'failed' ? 'customers.import.failedTitle' : 'customers.import.doneTitle') }}</h2>
        <p v-if="importActive(live.status)" class="mt-1 flex items-center gap-2 text-body text-muted"><UiSpinner />{{ t('customers.import.queuedBody') }}</p>
        <p v-else-if="live.status === 'failed'" class="mt-1 text-body text-muted">{{ t('customers.import.failedBody') }}</p>
        <dl v-else class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div v-for="s in tiles(live, ['created', 'updated', 'duplicates', 'rejected'])" :key="s.id" class="flex flex-col-reverse justify-end rounded-control px-3 py-3" :class="TILE[s.tone]">
            <dd class="font-display text-h2 font-bold tabular-nums">{{ num(s.n) }}</dd>
            <dt class="text-caption">{{ t(`customers.import.count.${s.id}`) }}</dt>
          </div>
        </dl>
        <p v-if="live.consent && live.status === 'done'" class="mt-3 flex items-start gap-2 text-caption text-muted">
          <UiIcon name="info" :size="16" class="mt-0.5" />{{ t('customers.import.consentResult', { granted: num(live.consent.granted ?? 0), already: num(live.consent.already_granted ?? 0), optedOut: num(live.consent.opted_out ?? 0) }) }}
        </p>
        <div class="mt-5 flex flex-wrap gap-3">
          <UiButton to="/contacts" size="sm">{{ t('customers.import.seeContacts') }}</UiButton>
          <UiButton variant="secondary" size="sm" @click="startOver">{{ t('customers.import.another') }}</UiButton>
        </div>
      </UiCard>

      <UiCard class="mt-6" :title="t('customers.import.history.title')" :description="t('customers.import.history.sub')" flush>
        <p v-if="historyFailed && !history" class="flex flex-wrap items-center justify-between gap-2 px-5 py-4 sm:px-6 text-body text-muted">{{ t('customers.import.history.failed') }}<UiButton variant="secondary" size="sm" @click="loadHistory">{{ t('ui.error.retry') }}</UiButton></p>
        <div v-else-if="!history" class="px-5 py-4 sm:px-6"><UiSkeleton class="h-16 w-full" /></div>
        <p v-else-if="!history.length" class="px-5 py-4 sm:px-6 text-body text-muted">{{ t('customers.import.history.none') }}</p>
        <ul v-else class="divide-y divide-line">
          <li v-for="(h, i) in history" :key="h.id ?? i" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 sm:px-6">
            <div class="min-w-0 flex-1">
              <p class="flex flex-wrap items-center gap-2 text-body">
                <bdi class="font-semibold">{{ h.created_at ? formatDateTime(h.created_at, locale, timeZone) : t('customers.import.history.item') }}</bdi>
                <UiBadge :tone="importTone(h.status)">{{ t(`customers.import.status.${h.status}`) }}</UiBadge>
              </p>
              <p class="mt-0.5 text-caption text-muted">
                <template v-if="importActive(h.status)">
                  <template v-if="h.progress?.total">{{ t('customers.import.history.progress', { done: num(h.progress.processed), total: num(h.progress.total) }) }}</template>
                  <template v-else>{{ t('customers.import.history.working', { n: num(h.rows) }) }}</template>
                </template>
                <template v-else-if="h.status === 'failed'">{{ t(h.error === 'import-too-large' ? 'customers.import.errors.tooManyRows' : 'customers.import.failedBody') }}</template>
                <template v-else>{{ t('customers.import.history.summary', { created: num(h.created), updated: num(h.updated), rejected: num(h.rejected) }) }}</template>
                <template v-if="h.finished_at && !importActive(h.status)"> · {{ t('customers.import.history.finished', { when: formatDateTime(h.finished_at, locale, timeZone) }) }}</template>
              </p>
              <span v-if="importActive(h.status) && importProgress(h.progress) !== null" class="mt-1.5 block h-1.5 w-full max-w-64 overflow-hidden rounded-chip bg-line" role="progressbar" :aria-label="t('customers.import.history.progressLabel')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="Math.round(importProgress(h.progress)! * 100)">
                <span class="block h-full rounded-chip bg-indigo" :style="{ width: `${Math.round(importProgress(h.progress)! * 100)}%` }" />
              </span>
            </div>
            <UiSpinner v-if="importActive(h.status)" />
          </li>
        </ul>
      </UiCard>
    </template>
  </UiPage>
</template>
