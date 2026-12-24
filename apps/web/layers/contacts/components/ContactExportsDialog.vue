<script setup lang="ts">
import { customerFilterChips, exportActive, exportTone, fileSize, type ContactExport, type CustomersQuery } from '../utils/customers'

/**
 * Export the contacts as a spreadsheet (#78, owners and admins): ask for one with the list's filters, see the last
 * ones and download a ready file. Files are built in the background (Trik emails the link) and kept 72 hours.
 */
/** `query`: the list's filters and search as the API takes them (the export is asked with the same). */
const props = defineProps<{ query: CustomersQuery }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const toast = useToast()

const exports = ref<ContactExport[] | null>(null)
const failed = ref<ApiError | null>(null)
const requesting = ref(false)
const notice = ref<{ tone: 'success' | 'danger' | 'warning'; text: string } | null>(null)
const downloading = ref<string | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined
let key = crypto.randomUUID()

async function load() {
  clearTimeout(timer)
  try {
    exports.value = (await call(useApi().GET('/contacts/exports', { params: inWorkspace() }))).data ?? []
    failed.value = null
    // a file being built: look again shortly, while the dialog is open
    if (open.value && exports.value.some((e) => exportActive(e.status))) timer = setTimeout(load, 5000)
  } catch (e) {
    failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  }
}
watch(open, (v) => {
  clearTimeout(timer)
  if (!v) return
  notice.value = null
  void load()
}, { immediate: true })
onBeforeUnmount(() => clearTimeout(timer))

async function request() {
  if (requesting.value) return
  requesting.value = true
  notice.value = null
  try {
    const made = (await call(useApi().POST('/contacts/exports', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: props.query }))).data
    key = crypto.randomUUID()
    exports.value = [made, ...(exports.value ?? []).filter((e) => e.id !== made.id)]
    notice.value = { tone: 'success', text: t('customers.export.requested') }
    clearTimeout(timer)
    timer = setTimeout(load, 4000)
  } catch (e) {
    const text = !(e instanceof ApiError) ? t('errors.generic')
      : e.status === 429 ? t('customers.export.limit')
        : e.code === 'pii-required' || e.code === 'export-not-visible' ? t('customers.piiRequired')
          : t(problemMessageKey(e.problem))
    notice.value = { tone: e instanceof ApiError && e.status === 429 ? 'warning' : 'danger', text }
  } finally {
    requesting.value = false
  }
}

async function download(e: ContactExport) {
  downloading.value = e.id
  notice.value = null
  try {
    const file = await call(useApi().GET('/contacts/exports/{export}/download', { params: { ...inWorkspace(), path: { export: e.id } }, parseAs: 'blob' })) as unknown as Blob
    const url = URL.createObjectURL(file)
    const a = Object.assign(document.createElement('a'), { href: url, download: `trik-contacts-${(e.created_at ?? new Date().toISOString()).slice(0, 10)}.csv` })
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } catch (err) {
    // 410: the file was deleted after 72 hours (or is not ready): say so and show the list as it is now
    if (err instanceof ApiError && err.status === 410) {
      notice.value = { tone: 'warning', text: t('customers.export.expired') }
      void load()
    } else if (err instanceof ApiError && err.code === 'export-not-visible') {
      notice.value = { tone: 'warning', text: t('customers.export.notVisible') }
    } else toast.error(t(err instanceof ApiError ? problemMessageKey(err.problem) : 'errors.generic'))
  } finally {
    downloading.value = null
  }
}

const num = (n: number) => formatNumber(n, locale.value)
const size = (bytes: number | null) => { const s = fileSize(bytes); return s ? t(`customers.export.size.${s.unit}`, { n: num(s.value) }) : '' }
const chipLabel = useCustomerFilterLabel()
const filterLabel = (f: ContactExport['filters'] | CustomersQuery) => customerFilterChips(f).map(chipLabel)
const current = computed(() => filterLabel(props.query))
</script>

<template>
  <UiModal v-model="open" :title="t('customers.export.title')" size="md">
    <p class="text-body text-muted">{{ t('customers.export.body') }}</p>
    <div class="mt-4 rounded-control border border-line bg-surface-sunken px-4 py-3">
      <p class="text-body">
        <span class="font-semibold">{{ t('customers.export.what') }}</span>
        {{ current.length ? t('customers.export.filtered') : t('customers.export.everyone') }}
        <bdi v-for="c in current" :key="c" class="ms-1 inline-block rounded-chip bg-ink/[.06] px-2 py-0.5 text-caption font-semibold">{{ c }}</bdi>
      </p>
      <p class="mt-1 flex items-start gap-2 text-caption text-muted"><UiIcon name="mail" :size="15" class="mt-0.5" />{{ t('customers.export.emailNote') }}</p>
      <UiButton class="mt-3" size="sm" :loading="requesting" data-request-export @click="request"><UiIcon name="download" :size="15" />{{ t('customers.export.request') }}</UiButton>
    </div>
    <UiAlert v-if="notice" :tone="notice.tone" class="mt-3" live="polite">{{ notice.text }}</UiAlert>

    <h3 class="mt-6 mb-2 text-sm font-semibold text-muted">{{ t('customers.export.recent') }}</h3>
    <UiErrorState v-if="failed && !exports" compact :message="t(problemMessageKey(failed.problem))" :request-id="failed.problem.requestId" @retry="load" />
    <UiSkeleton v-else-if="!exports" class="h-24 w-full" />
    <p v-else-if="!exports.length" class="text-body text-muted">{{ t('customers.export.none') }}</p>
    <ul v-else class="divide-y divide-line rounded-card border border-line">
      <li v-for="e in exports" :key="e.id" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-2 text-body">
            <bdi class="font-semibold">{{ formatDateTime(e.created_at, locale) }}</bdi>
            <UiBadge :tone="exportTone(e.status)">{{ t(`customers.export.status.${e.status}`) }}</UiBadge>
          </p>
          <p class="mt-0.5 text-caption text-muted">
            <template v-if="e.rows !== null">{{ t('customers.export.rows', { n: num(e.rows) }, e.rows) }}</template>
            <template v-if="size(e.size)"> · <bdi>{{ size(e.size) }}</bdi></template>
            <template v-for="f in filterLabel(e.filters)" :key="f"> · <bdi>{{ f }}</bdi></template>
            <template v-if="e.status === 'ready' && e.expires_at"> · {{ t('customers.export.until', { when: formatDateTime(e.expires_at, locale) }) }}</template>
            <template v-if="e.status === 'failed'"> · {{ t('customers.export.failedHint') }}</template>
          </p>
        </div>
        <UiButton v-if="e.status === 'ready'" variant="secondary" size="sm" :loading="downloading === e.id" :aria-label="t('customers.export.downloadOf', { when: formatDateTime(e.created_at, locale) })" @click="download(e)"><UiIcon name="download" :size="15" />{{ t('customers.export.download') }}</UiButton>
      </li>
    </ul>
    <template #footer>
      <UiButton variant="secondary" @click="open = false">{{ t('ui.close') }}</UiButton>
    </template>
  </UiModal>
</template>
