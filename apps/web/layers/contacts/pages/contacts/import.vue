<script setup lang="ts">
import { idempotencyKeeper } from '../../../inbox/utils/templates'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { canRunImport, ignoredColumns, importActive, importFileProblem, importOptions, importProgress, mappingRows, refusedRowsCsv, shownPhone, type ImportReport } from '../../utils/customers'

/**
 * Import contacts from a CSV file (#55), in three steps: choose the file, check it (a dry run: which columns Trik
 * recognised, the rows it refuses and why, a preview; nothing is saved), then import. Big files are finished in
 * the background: the list of past imports under the steps shows how they went.
 */
const { t, locale } = useI18n()
const toast = useToast()
const { can, loaded } = usePermissions()
const { enabled } = useFeatures()
const session = useSessionStore()
const { defs, reload: reloadDefs } = useContactAttributes()
const when = useWhen()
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

/** Another file: not while one is being checked, or the check on screen would be of a file that is not the one imported. */
function take(next: File | null) {
  if (busy.value) return
  file.value = next
  failure.value = null
}
const pick = (e: Event) => take((e.target as HTMLInputElement).files?.[0] ?? null)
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
  const workspace = session.workspaceId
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
    return workspace === session.workspaceId ? res.data : null
  } catch (e) {
    if (workspace !== session.workspaceId) return null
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
  keys.reset() // the customers may change before the same file is checked again: that is a new question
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
  toast.success(t(importActive(report.status) ? 'customers.import.toast.queued' : 'customers.import.toast.done', { n: num(report.created + report.updated) }, report.created + report.updated))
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
  const workspace = session.workspaceId
  try {
    const list = (await call(useApi().GET('/contacts/imports', { params: inWorkspace() }))).data ?? []
    if (gone || workspace !== session.workspaceId) return
    history.value = list
    historyFailed.value = false
    if (history.value.some((i) => importActive(i.status))) timer = setTimeout(loadHistory, 5000)
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) unavailable.value = true
    if (gone || workspace !== session.workspaceId) return
    historyFailed.value = true
    // one missed answer must not leave a running import "in progress" for good
    if ([...(history.value ?? []), ...(result.value ? [result.value] : [])].some((i) => importActive(i.status))) timer = setTimeout(loadHistory, 15_000)
  }
}
watch(mayImport, loadHistory, { immediate: true })
onBeforeUnmount(() => { gone = true; clearTimeout(timer) })
// Another workspace (Ctrl+2, or the switcher): a file checked for one shop is never one click away from another's customers.
watch(() => session.workspaceId, () => {
  startOver()
  unavailable.value = false
  history.value = null
  void loadHistory()
})
/** The queued import of this visit, as the list last saw it (so the result card follows it to "Done"). */
const live = computed<ImportReport | null>(() => {
  const r = result.value
  return (r?.id && history.value?.find((i) => i.id === r.id)) || r
})

const allHistory = ref(false)
/** The refused rows on screen: the report holds up to 100, twenty show at a time. */
const errorsShown = ref(20)
const shownErrors = computed(() => (checked.value?.errors ?? []).slice(0, errorsShown.value))
const over = ref(false)
function drop(e: DragEvent) {
  over.value = false
  const dropped = e.dataTransfer?.files?.[0]
  if (dropped) take(dropped)
}

const mapping = computed(() => mappingRows(checked.value?.columns, defs.value))
const ignored = computed(() => ignoredColumns(checked.value?.columns))
// keyed by its place in the file: two rows may hold the same phone (#555)
const preview = computed(() => (checked.value?.preview ?? []).slice(0, 5).map((row, i) => ({ ...row, _row: i })))
const cell = (row: Record<string, unknown>, key: string) => (typeof row[key] === 'string' || typeof row[key] === 'number' ? String(row[key]) : '')
/** The first saved value of a field, beside the column it came from. */
const example = (id: string) => {
  const attribute = id.startsWith('attribute:') ? id.slice(10) : null
  for (const row of (checked.value?.preview ?? []) as Record<string, unknown>[]) {
    const v = attribute ? cell((row.attributes ?? {}) as Record<string, unknown>, attribute) : cell(row, id)
    if (v) return id === 'phone' ? shownPhone(v, formatPhone) : id === 'language' ? languageName(v) : v
  }
  return '—'
}
const languageName = (v: string) => (v === 'ar' || v === 'en' ? t(`customers.profile.languages.${v}`) : '—')
const mappingColumns = computed<TableColumn[]>(() => [
  { id: 'field', label: t('customers.import.mapping.field'), primary: true },
  { id: 'header', label: t('customers.import.mapping.header') },
  { id: 'example', label: t('customers.import.mapping.example') },
])
/** The custom fields the file fills, as columns of the preview (three at most: it is a sample). */
const attributeColumns = computed(() => mapping.value.filter((m) => m.field === 'attribute').slice(0, 3))
const attributeOf = (row: Record<string, unknown>, id: string) => cell((row.attributes ?? {}) as Record<string, unknown>, id.slice(10)) || '—'
const previewColumns = computed<TableColumn[]>(() => [
  { id: 'phone', label: t('contacts.col.phone'), primary: true, class: 'whitespace-nowrap' },
  { id: 'name', label: t('contacts.col.name') },
  { id: 'email', label: t('customers.col.email') },
  { id: 'language', label: t('customers.profile.language') },
  ...attributeColumns.value.map((m, i) => ({ id: `field${i}`, label: m.label ?? '' })),
])
const errorColumns = computed<TableColumn[]>(() => [
  { id: 'line', label: t('consent.import.errors.line'), primary: true, class: 'whitespace-nowrap' },
  { id: 'value', label: t('consent.import.errors.value') },
  { id: 'reason', label: t('consent.import.errors.reason') },
])
type CountId = 'rows' | 'valid' | 'created' | 'updated' | 'duplicates' | 'rejected'
const HINTS: Partial<Record<CountId, string>> = { rows: 'customers.import.hint.rows', duplicates: 'customers.import.hint.duplicates', rejected: 'customers.import.hint.rejected' }
const tiles = (r: ImportReport, ids: CountId[]) => ids.map((id) => ({
  id, n: r[id],
  hint: id === 'valid' && r.created + r.updated > 0 ? t('customers.import.hint.valid', { created: num(r.created), updated: num(r.updated) }) : HINTS[id] && r[id] > 0 ? t(HINTS[id]!) : '',
  tone: id === 'rejected' && r[id] > 0 ? 'text-danger' : '',
}))
const STATUS = { preview: 'mute', queued: 'info', running: 'info', done: 'ok', failed: 'bad' } as const

/** The refused rows as a file, to fix and send again (the report holds the first 100). */
function save(text: string, name: string) {
  const url = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }))
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}
function downloadRefused() {
  if (!checked.value) return
  save(refusedRowsCsv(checked.value.errors, { line: t('consent.import.errors.line'), column: t('customers.import.mapping.header'), value: t('consent.import.errors.value'), reason: t('consent.import.errors.reason') }, (code) => t(`customers.import.reasons.${code}`)), 'trik-import-rows-to-fix.csv')
}
const downloadExample = () => save(`\uFEFF${t('customers.import.rules.sample').replaceAll('\n', '\r\n')}\r\n`, 'trik-import-example.csv')
const stepIndex = computed(() => STEPS.indexOf(step.value))
</script>

<template>
  <UiFrame :side-label="t('customers.menu')">
    <template #side><CustomersSide current="import" /></template>
    <template #topbar>
      <NuxtLink to="/contacts" class="relative inline-flex items-center gap-1 text-muted hit-44 hover:text-ink"><UiIcon name="arrowStart" :size="14" />{{ t('customers.title') }}</NuxtLink>
      <span class="text-muted max-md:hidden" aria-hidden="true">/</span>
      <h1 class="font-display text-h1 font-bold tracking-[-0.01em] max-md:text-h2">{{ t('customers.import.title') }}</h1>
      <ol v-if="mayImport && !unavailable" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-caption max-md:basis-full" :aria-label="t('customers.import.steps.label')">
        <li v-for="(s, i) in STEPS" :key="s" class="flex items-center gap-1.5" :aria-current="s === step ? 'step' : undefined">
          <span class="grid size-5 place-items-center rounded-pill font-semibold tabular-nums" :class="s === step ? 'bg-indigo text-white' : stepIndex > i ? 'bg-success-bg text-success' : 'bg-surface-sunken text-muted'">
            <UiIcon v-if="stepIndex > i" name="check" :size="12" /><template v-else>{{ num(i + 1) }}</template>
          </span>
          <span :class="s === step ? 'font-semibold' : 'text-muted'">{{ t(`customers.import.steps.${s}`) }}</span>
          <UiIcon v-if="i < STEPS.length - 1" name="chevronRight" :size="14" class="text-muted" />
        </li>
      </ol>
      <div class="ms-auto flex items-center gap-2">
        <UiHelp :title="t('customers.import.title')" :text="t('customers.import.sub')" :href="helpUrl('customer-import', locale)" />
        <UiButton v-if="can('contacts.contacts.export')" size="sm" variant="secondary" :to="{ path: '/contacts', query: { exports: '1' } }"><UiIcon name="download" :size="14" />{{ t('customers.export.action') }}</UiButton>
      </div>
    </template>

    <UiProblemState v-if="unavailable" kind="feature-off" centered class="m-auto" :title="t('customers.unavailable.title')" :body="t('customers.unavailable.body')" />
    <UiProblemState v-else-if="loaded && !mayImport" kind="permission" centered class="m-auto" :title="t('customers.import.noPermission.title')" :body="t('customers.import.noPermission.body')" />

    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <div v-else class="grid gap-4 px-gutter py-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start desk:grid-cols-[minmax(0,1fr)_22.5rem]">
      <div class="min-w-0 space-y-4">
        <!-- 1. the file -->
        <form v-if="step === 'file'" id="import-file" novalidate class="rounded-card border border-line p-4" @submit.prevent="check">
          <h2 ref="heading" tabindex="-1" class="text-title font-semibold outline-none">{{ t('customers.import.fileTitle') }}</h2>
          <p class="mt-0.5 mb-4 text-muted">{{ t('customers.import.fileSub') }}</p>
          <UiField v-slot="{ id, describedBy, invalid }" :label="t('consent.import.file.label')" :hint="t('customers.import.file.hint')" :error="fileError">
            <input :id="id" ref="input" type="file" accept=".csv,.txt,text/csv,text/plain" class="sr-only" :disabled="!!busy" :aria-describedby="describedBy" :aria-invalid="invalid" @change="pick">
            <div class="flex flex-wrap items-center gap-3 rounded-card border border-dashed px-4 py-6" :class="[fileError ? 'border-danger' : over ? 'border-indigo bg-surface-selected' : 'border-line-strong']" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop">
              <UiButton variant="secondary" :disabled="!!busy" @click="input?.click()"><UiIcon name="upload" :size="16" />{{ t(file ? 'consent.import.file.change' : 'consent.import.file.choose') }}</UiButton>
              <p v-if="file" class="min-w-0 flex-1"><bdi class="font-semibold break-all">{{ file.name }}</bdi> <span class="text-caption text-muted">{{ sizeLabel(file.size) }}</span></p>
              <p v-else class="text-muted">{{ t('customers.import.file.drop') }}</p>
            </div>
          </UiField>
          <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
          <div class="mt-4 flex justify-end gap-2">
            <UiButton to="/contacts" variant="ghost">{{ t('ui.cancel') }}</UiButton>
            <UiButton type="submit" :loading="busy === 'check'" :disabled="session.suspended">{{ t('customers.import.check') }}</UiButton>
          </div>
        </form>

        <!-- 2. the check (a dry run) -->
        <template v-else-if="step === 'check' && checked">
          <section class="overflow-hidden rounded-card border border-line">
            <div class="flex flex-wrap items-center gap-3 px-4 py-3">
              <div class="min-w-0 flex-1">
                <h2 ref="heading" tabindex="-1" class="text-title font-semibold outline-none">{{ t('customers.import.checkTitle') }}</h2>
                <p class="text-caption text-muted"><bdi class="font-semibold break-all text-ink">{{ file?.name }}</bdi> · {{ file ? sizeLabel(file.size) : '' }} · {{ t('customers.import.checkSub') }}</p>
              </div>
              <UiButton size="sm" variant="secondary" :disabled="!!busy" @click="startOver">{{ t('customers.import.another') }}</UiButton>
            </div>
            <dl class="grid grid-cols-2 gap-px border-t border-line bg-line sm:grid-cols-4">
              <div v-for="s in tiles(checked, ['rows', 'valid', 'duplicates', 'rejected'])" :key="s.id" class="bg-surface px-3.5 py-2.5">
                <dt class="text-caption text-muted">{{ t(`customers.import.count.${s.id}`) }}</dt>
                <dd><span class="block text-title font-semibold tabular-nums" :class="s.tone">{{ num(s.n) }}</span><span v-if="s.hint" class="block text-caption text-muted">{{ s.hint }}</span></dd>
              </div>
            </dl>
          </section>
          <UiAlert v-if="!checked.valid" tone="danger" :title="t('customers.import.nothingTitle')">{{ t('customers.import.nothingBody') }}</UiAlert>

          <section class="overflow-hidden rounded-card border border-line">
            <h3 class="px-4 py-3 font-semibold">{{ t('customers.import.mapping.title') }}</h3>
            <UiTable class="!rounded-none !border-x-0 !border-b-0 max-md:px-3" :caption="t('customers.import.mapping.title')" :columns="mappingColumns" :rows="mapping" row-key="id" stack data-mapping>
              <template #cell-field="{ row }"><bdi>{{ row.field === 'attribute' ? row.label : t(`customers.import.mapping.fields.${row.field}`) }}</bdi><UiChip v-if="row.field === 'attribute'" class="ms-2">{{ t('customers.import.mapping.custom') }}</UiChip></template>
              <template #cell-header="{ row }">
                <span v-if="row.header" class="inline-flex items-center gap-1.5"><bdi>{{ row.header }}</bdi><UiIcon name="check" :size="14" class="text-success" /></span>
                <span v-else class="text-muted">{{ t(row.field === 'phone' ? 'customers.import.mapping.firstColumn' : 'customers.import.mapping.notFound') }}</span>
              </template>
              <template #cell-example="{ row }"><bdi class="break-words" :dir="row.field === 'phone' || row.field === 'email' ? 'ltr' : 'auto'">{{ example(row.id) }}</bdi></template>
            </UiTable>
            <p v-if="ignored.length" class="border-t border-line px-4 py-2.5 text-caption text-muted">
              {{ t('customers.import.mapping.ignored') }}
              <UiChip v-for="c in ignored" :key="c" class="ms-1"><bdi>{{ c }}</bdi></UiChip>
              <NuxtLink v-if="can('contacts.attributes.manage')" to="/settings/custom-fields" class="ms-1 font-medium text-indigo hover:underline">{{ t('customers.fields.add') }}</NuxtLink>
            </p>
          </section>

          <section v-if="preview.length" class="overflow-hidden rounded-card border border-line">
            <h3 class="px-4 py-3 font-semibold">{{ t('customers.import.previewTitle') }} <span class="ms-1 text-caption font-normal text-muted">{{ t('customers.import.previewOf', { n: num(preview.length), total: num(checked.valid) }) }}</span></h3>
            <UiTable class="!rounded-none !border-x-0 !border-b-0 max-md:px-3" :caption="t('customers.import.previewTitle')" :columns="previewColumns" :rows="preview" :row-key="(r) => String(r._row)" stack :stack-below="560">
              <template #cell-phone="{ row }"><bdi dir="ltr">{{ shownPhone(cell(row, 'phone'), formatPhone) }}</bdi></template>
              <template #cell-name="{ row }"><bdi>{{ cell(row, 'name') || '—' }}</bdi></template>
              <template #cell-email="{ row }"><bdi dir="ltr" class="break-all">{{ cell(row, 'email') || '—' }}</bdi></template>
              <template #cell-language="{ row }">{{ languageName(cell(row, 'language')) }}</template>
              <template v-for="(m, i) in attributeColumns" :key="m.id" #[`cell-field${i}`]="{ row }"><bdi>{{ attributeOf(row, m.id) }}</bdi></template>
            </UiTable>
          </section>

          <section v-if="checked.errors.length" class="overflow-hidden rounded-card border border-line">
            <div class="flex flex-wrap items-center gap-2 px-4 py-3">
              <h3 class="font-semibold">{{ t('customers.import.errorsTitle') }}</h3><UiChip v-if="checked.rejected" tone="bad">{{ num(checked.rejected) }}</UiChip>
              <button type="button" class="relative ms-auto text-caption font-medium text-indigo hit-44 hover:underline" @click="downloadRefused">{{ t('customers.import.downloadRows', { n: num(checked.errors.length) }, checked.errors.length) }}</button>
            </div>
            <UiTable class="!rounded-none !border-x-0 !border-b-0 max-md:px-3" :caption="t('customers.import.errorsTitle')" :columns="errorColumns" :rows="shownErrors" :row-key="(r) => `${r.line}:${r.column ?? ''}:${r.reason}`" stack>
              <template #cell-line="{ row }">{{ num(row.line) }}</template>
              <template #cell-value="{ row }"><bdi v-if="row.value" class="break-words" dir="auto">{{ row.value }}</bdi><span v-else class="text-muted">{{ t('customers.import.emptyCell') }}</span></template>
              <template #cell-reason="{ row }">{{ t(`customers.import.reasons.${row.reason}`) }}<template v-if="row.column">&nbsp;<bdi class="text-muted">({{ row.column }})</bdi></template></template>
            </UiTable>
            <p v-if="checked.errors.length > shownErrors.length || checked.rejected > checked.errors.length" class="flex items-center justify-between gap-2 border-t border-line px-4 py-2.5 text-caption text-muted">
              {{ t('consent.import.errors.more', { n: num(shownErrors.length) }) }}
              <UiButton v-if="checked.errors.length > shownErrors.length" size="sm" variant="secondary" @click="errorsShown += 20">{{ t('ui.pagination.more') }}</UiButton>
            </p>
          </section>
        </template>

        <!-- 3. the result -->
        <section v-else-if="step === 'done' && live" class="overflow-hidden rounded-card border border-line">
          <div class="px-4 py-3">
            <h2 ref="heading" tabindex="-1" class="text-title font-semibold outline-none">{{ t(importActive(live.status) ? 'customers.import.queuedTitle' : live.status === 'failed' ? 'customers.import.failedTitle' : 'customers.import.doneTitle') }}</h2>
            <p v-if="importActive(live.status)" class="mt-1 flex items-center gap-2 text-muted"><UiSpinner :size="16" />{{ t('customers.import.queuedBody') }}</p>
            <p v-else-if="live.status === 'failed'" class="mt-1 text-muted">{{ t('customers.import.failedBody') }}</p>
          </div>
          <dl v-if="live.status === 'done'" class="grid grid-cols-2 gap-px border-y border-line bg-line sm:grid-cols-4">
            <div v-for="s in tiles(live, ['created', 'updated', 'duplicates', 'rejected'])" :key="s.id" class="bg-surface px-3.5 py-2.5">
              <dt class="text-caption text-muted">{{ t(`customers.import.count.${s.id}`) }}</dt><dd class="text-title font-semibold tabular-nums" :class="s.tone">{{ num(s.n) }}</dd>
            </div>
          </dl>
          <p v-if="live.consent && live.status === 'done'" class="flex items-start gap-2 px-4 pt-3 text-caption text-muted">
            <UiIcon name="info" :size="16" class="mt-0.5 shrink-0" />{{ t('customers.import.consentResult', { granted: num(live.consent.granted ?? 0), already: num(live.consent.already_granted ?? 0), optedOut: num(live.consent.opted_out ?? 0) }) }}
          </p>
          <div class="flex flex-wrap gap-2 px-4 py-3">
            <UiButton to="/contacts" size="sm">{{ t('customers.import.seeContacts') }}</UiButton>
            <UiButton variant="secondary" size="sm" @click="startOver">{{ t('customers.import.another') }}</UiButton>
          </div>
        </section>
      </div>

      <div class="min-w-0 space-y-4">
        <section v-if="step === 'check' && checked?.valid" class="rounded-card border border-line p-4">
          <h2 class="text-title font-semibold">{{ t('customers.import.optionsTitle') }}</h2>
          <p class="mt-1 text-caption text-muted">{{ t('customers.import.keepNote') }}</p>
          <div v-if="mayOverwrite" class="mt-3"><UiCheckbox v-model="options.overwrite" :label="t('customers.import.overwrite')" :description="t('customers.import.overwriteHint')" /></div>
          <div v-if="mayConsent" class="mt-3">
            <UiCheckbox v-model="options.consent" :label="t('customers.import.consent')" :description="t('customers.import.consentHint')" />
            <div v-if="options.consent" class="ms-6.5 mt-2.5 rounded-card border px-3 py-2.5" :class="attestError ? 'border-danger bg-danger-bg' : 'border-line bg-surface-sunken'">
              <UiCheckbox v-model="options.attested" :label="t('consent.attest')" :description="t('consent.attestHint')" :error="attestError" />
            </div>
          </div>
          <UiAlert v-if="failure" tone="danger" class="mt-3" live="assertive">{{ failure }}</UiAlert>
          <UiButton class="mt-4" block :loading="busy === 'run'" :disabled="session.suspended" data-run-import @click="run">{{ t('customers.import.run', { n: num(checked.valid) }, checked.valid) }}</UiButton>
          <p class="mt-2 text-center text-caption text-muted">{{ t(checked.valid > 2000 ? 'customers.import.inBackground' : 'customers.import.inSeconds') }}</p>
        </section>

        <section class="rounded-card border border-line px-4 py-3" :aria-label="t('customers.import.history.title')">
          <h2 class="font-semibold">{{ t('customers.import.history.title') }}</h2>
          <p v-if="historyFailed && !history" class="mt-2 flex flex-wrap items-center justify-between gap-2 text-muted">{{ t('customers.import.history.failed') }}<UiButton variant="secondary" size="sm" @click="loadHistory">{{ t('ui.error.retry') }}</UiButton></p>
          <UiSkeleton v-else-if="!history" class="mt-2 h-16 w-full" />
          <p v-else-if="!history.length" class="mt-1 text-muted">{{ t('customers.import.history.none') }}</p>
          <ul v-else class="mt-1 divide-y divide-line-soft">
            <li v-for="(h, i) in allHistory ? history : history.slice(0, 4)" :key="h.id ?? i" class="flex items-center gap-3 py-2.5">
              <div class="min-w-0 flex-1">
                <p><bdi>{{ h.created_at ? when(h.created_at, true) : t('customers.import.history.item') }}</bdi></p>
                <p class="text-caption text-muted">
                  <template v-if="importActive(h.status)">{{ h.progress?.total ? t('customers.import.history.progress', { done: num(h.progress.processed), total: num(h.progress.total) }, h.progress.total) : t('customers.import.history.working', { n: num(h.rows) }, h.rows) }}</template>
                  <template v-else-if="h.status === 'failed'">{{ t(h.error === 'import-too-large' ? 'customers.import.errors.tooManyRows' : 'customers.import.failedBody') }}</template>
                  <template v-else>{{ t('customers.import.history.summary', { created: num(h.created), updated: num(h.updated), rejected: num(h.rejected) }) }}</template>
                  <template v-if="h.finished_at && !importActive(h.status)"> · {{ t('customers.import.history.finished', { when: when(h.finished_at) }) }}</template>
                </p>
                <UiProgress v-if="importActive(h.status) && importProgress(h.progress) !== null" class="mt-1.5" :value="Math.round(importProgress(h.progress)! * 100)" :label="t('customers.import.history.progressLabel')" />
              </div>
              <UiChip :tone="STATUS[h.status]">{{ t(`customers.import.status.${h.status}`) }}</UiChip>
            </li>
          </ul>
          <button v-if="!allHistory && (history?.length ?? 0) > 4" type="button" class="relative mt-1 text-caption font-medium text-indigo hit-44 hover:underline" @click="allHistory = true">{{ t('customers.import.history.all', { n: num(history!.length) }) }}</button>
        </section>

        <section class="rounded-card border border-line px-4 py-3">
          <div class="flex items-center justify-between gap-2"><h2 class="font-semibold">{{ t('customers.import.rules.title') }}</h2><button type="button" class="relative text-caption font-medium text-indigo hit-44 hover:underline" @click="downloadExample">{{ t('customers.import.rules.example') }}</button></div>
          <ul class="mt-2 list-disc space-y-1 ps-4 text-caption text-muted">
            <li>{{ t('customers.import.rules.limits') }}</li>
            <li>{{ t('customers.import.rules.headers') }}</li>
            <li>{{ t('customers.import.rules.phones') }}</li>
            <li>{{ t('customers.import.rules.existing') }}</li>
          </ul>
        </section>
      </div>
    </div>
  </UiFrame>
</template>
