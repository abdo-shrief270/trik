<script setup lang="ts">
import type { components } from '~/types/api'
import { fileSize } from '../../contacts/utils/customers'
import { exportBuilding, exportChip, exportErrorKey } from '../utils/list'

/**
 * Orders as a spreadsheet (W3, W5; feature `order_exports`, permission `orders.orders.export`): ask for the list or the
 * confirmation board as it is filtered now, see the last exports of both, download a ready one. Files are built in the
 * background (Trik emails a link to `/orders?export=<id>`), at most 5 a day, and kept 72 hours; the dialog says so, and
 * why a request or a download was refused. `body`: the filters as the API takes them; `chips`: the same in words;
 * `focus`: the export the emailed link is about.
 */
type OrderExport = components['schemas']['OrderExport']
type ExportBody = Omit<NonNullable<import('~/types/api').paths['/orders/exports']['post']['requestBody']>['content']['application/json'], 'kind'>
const props = defineProps<{ kind: 'orders' | 'board'; body: ExportBody; chips: string[]; focus?: string | null }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { view } = useFeatures()

const exports = ref<OrderExport[] | null>(null)
const failed = ref<ApiError | null>(null)
const requesting = ref(false)
const downloading = ref<string | null>(null)
const notice = ref<{ tone: 'success' | 'danger' | 'warning'; text: string } | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined
let turn = 0

const asError = (e: unknown) => (e instanceof ApiError ? e : new ApiError(toProblem(0, null)))
function explain(e: unknown): { tone: 'warning' | 'danger'; text: string } {
  const problem = asError(e).problem
  const key = exportErrorKey(problem.code)
  return { tone: key ? 'warning' : 'danger', text: t(key ?? problemMessageKey(problem)) }
}
async function load() {
  clearTimeout(timer)
  const mine = ++turn
  try {
    const data = (await call(useApi().GET('/orders/exports', { params: inWorkspace() }))).data ?? []
    if (mine !== turn) return
    exports.value = data
    failed.value = null
    // one being built: look again shortly, while the dialog is open
    if (open.value && data.some((e) => exportBuilding(e.status))) timer = setTimeout(load, 5000)
  } catch (e) {
    if (mine === turn) failed.value = asError(e)
  }
}
watch(open, (on) => {
  clearTimeout(timer)
  turn++
  if (!on) return
  notice.value = null
  void load()
}, { immediate: true })
watch(() => session.workspaceId, () => {
  turn++
  exports.value = null
  open.value = false
})
onBeforeUnmount(() => {
  turn++
  clearTimeout(timer)
})

const ask = useAttempt(async (key: string, body: ExportBody & { kind: 'orders' | 'board' }) => (await call(useApi().POST('/orders/exports', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body }))).data)
async function request() {
  if (requesting.value) return
  requesting.value = true
  notice.value = null
  try {
    const made = await ask.run({ ...props.body, kind: props.kind })
    if (!made) return
    exports.value = [made, ...(exports.value ?? []).filter((e) => e.id !== made.id)]
    notice.value = { tone: 'success', text: t('orders.export.requested') }
    clearTimeout(timer)
    timer = setTimeout(load, 4000)
  } catch (e) {
    notice.value = explain(e)
  } finally {
    requesting.value = false
  }
}
async function download(e: OrderExport) {
  if (downloading.value) return
  downloading.value = e.id
  notice.value = null
  try {
    const file = await call(useApi().GET('/orders/exports/{export}/download', { params: { ...inWorkspace(), path: { export: e.id } }, parseAs: 'blob' })) as unknown as Blob
    const url = URL.createObjectURL(file)
    const a = Object.assign(document.createElement('a'), { href: url, download: `trik-${e.kind}-${(e.created_at ?? new Date().toISOString()).slice(0, 10)}.csv` })
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } catch (err) {
    notice.value = explain(err)
    // 410: it has expired, or an erasure removed it: the list as it is now
    if (asError(err).status === 410) void load()
  } finally {
    downloading.value = null
  }
}

const num = (n: number) => formatNumber(n, locale.value)
const size = (bytes: number | null) => { const s = fileSize(bytes); return s ? t(`customers.export.size.${s.unit}`, { n: num(s.value) }) : '' }
/** What this person's file will hold: phones in clear and net profit only where they may see them. */
const holds = computed(() => {
  const phones = can('contacts.pii.view')
  const profit = view('profit') === 'on' && can('profit.finance.read')
  return t(`orders.export.holds.${phones ? (profit ? 'both' : 'phones') : profit ? 'profit' : 'neither'}`)
})
/** The emailed link's export is not in the list any more (or was another workspace's). */
const lost = computed(() => !!props.focus && !!exports.value && !exports.value.some((e) => e.id === props.focus))
</script>

<template>
  <UiModal v-model="open" :title="t('orders.export.title')" size="md">
    <p class="text-body text-muted">{{ t('orders.export.body') }}</p>
    <div class="mt-4 rounded-control border border-line bg-surface-sunken px-4 py-3">
      <p class="text-body">
        <span class="font-semibold">{{ t('customers.export.what') }}</span> {{ t(`orders.export.scope.${kind}${chips.length ? 'Filtered' : ''}`) }}
        <bdi v-for="c in chips" :key="c" class="ms-1 inline-block rounded-chip bg-ink/5 px-2 py-0.5 text-caption font-semibold">{{ c }}</bdi>
      </p>
      <p class="mt-1.5 text-caption text-muted">{{ holds }}</p>
      <p class="mt-1 flex items-start gap-2 text-caption text-muted"><UiIcon name="mail" :size="15" class="mt-0.5 shrink-0" />{{ t('customers.export.emailNote') }}</p>
      <UiButton class="mt-3" size="sm" :loading="requesting" data-request-export @click="request"><UiIcon name="download" :size="15" />{{ t('customers.export.request') }}</UiButton>
    </div>
    <UiAlert v-if="notice" :tone="notice.tone" class="mt-3" live="polite">{{ notice.text }}</UiAlert>
    <UiAlert v-else-if="lost" tone="warning" class="mt-3">{{ t('orders.export.lost') }}</UiAlert>

    <h3 class="mt-6 mb-2 text-body font-semibold text-muted">{{ t('customers.export.recent') }}</h3>
    <UiErrorState v-if="failed && !exports" compact :message="explain(failed).text" :request-id="failed.problem.requestId" @retry="load" />
    <UiSkeleton v-else-if="!exports" class="h-24 w-full" />
    <p v-else-if="!exports.length" class="text-body text-muted">{{ t('customers.export.none') }}</p>
    <ul v-else class="divide-y divide-line rounded-card border border-line">
      <li v-for="e in exports" :key="e.id" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3" :class="e.id === focus ? 'bg-surface-selected' : ''" :data-export="e.id">
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-2 text-body">
            <span class="font-semibold">{{ t(`orders.export.kind.${e.kind}`) }}</span>
            <UiChip :tone="exportChip(e.status)">{{ t(`customers.export.status.${e.status}`) }}</UiChip>
          </p>
          <p class="mt-0.5 text-caption text-muted">
            <bdi>{{ formatDateTime(e.created_at, locale) }}</bdi>
            <template v-if="e.rows !== null"> · {{ t(`orders.export.rows.${pluralForm(e.rows, locale)}`, { n: num(e.rows) }) }}</template>
            <template v-if="size(e.size)"> · <bdi>{{ size(e.size) }}</bdi></template>
            <template v-if="e.status === 'ready' && e.expires_at"> · {{ t('customers.export.until', { when: formatDateTime(e.expires_at, locale) }) }}</template>
            <template v-if="e.status === 'failed'"> · {{ t('customers.export.failedHint') }}</template>
          </p>
        </div>
        <UiButton v-if="e.status === 'ready'" :variant="e.id === focus ? 'primary' : 'secondary'" size="sm" :loading="downloading === e.id" :disabled="!!downloading" :aria-label="t('customers.export.downloadOf', { when: formatDateTime(e.created_at, locale) })" @click="download(e)"><UiIcon name="download" :size="15" />{{ t('customers.export.download') }}</UiButton>
      </li>
    </ul>
    <template #footer><UiButton variant="secondary" @click="open = false">{{ t('ui.close') }}</UiButton></template>
  </UiModal>
</template>
