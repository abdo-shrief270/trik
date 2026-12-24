<script setup lang="ts">
import { exportPending, exportStatus, exportTone, fileSize, type DataExport } from '../utils/billing'

/**
 * The data export on exit (#153), owners only: ask for a zip of the workspace's data (3 a day), see the last ones
 * and download a ready one before it expires (72 hours). The email's link (`?export=<id>`) marks its row.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const route = useRoute()
const toast = useToast()
const explain = useBillingError()

const list = ref<DataExport[]>([])
const loading = ref(true)
const failed = ref(false)
async function load(quiet = false) {
  if (!quiet) loading.value = true
  try {
    list.value = (await call(useApi().GET('/billing/exports', { params: inWorkspace() }))).data
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
watch(() => session.workspaceId, () => load(), { immediate: true })

// while one is being built, look again every few seconds (only with the tab in view)
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => { timer = setInterval(() => exportPending(list.value) && document.visibilityState === 'visible' && load(true), 5000) })
onBeforeUnmount(() => clearInterval(timer))

const request = useAttempt(async (key: string) =>
  (await call(useApi().POST('/billing/exports', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } } }))).data)
const limited = ref(false)
async function ask() {
  try {
    const made = await request.run()
    if (!made) return
    list.value = [made, ...list.value.filter((e) => e.id !== made.id)]
    toast.success(t('billing.export.requested'))
  } catch (e) {
    limited.value = e instanceof ApiError && e.code === 'export-limit'
    toast.error(explain(e))
  }
}

const downloading = ref<string | null>(null)
async function download(e: DataExport) {
  if (downloading.value) return
  downloading.value = e.id
  try {
    const res = await billingFile(`/billing/exports/${encodeURIComponent(e.id)}/download`, 'application/zip')
    saveBlob(await res.blob(), `trik-export-${(e.created_at ?? '').slice(0, 10) || e.id}.zip`)
  } catch (err) {
    toast.error(explain(err))
    // 410: it expired (or failed) meanwhile; show what it is now
    if (err instanceof ApiError && err.status === 410) void load(true)
  } finally {
    downloading.value = null
  }
}

const marked = computed(() => (typeof route.query.export === 'string' ? route.query.export : null))
watch([marked, loading], async ([id, busy]) => {
  if (!id || busy) return
  await nextTick()
  document.getElementById(`export-${id}`)?.scrollIntoView({ block: 'center' })
}, { immediate: true })
const whenOf = useWhen()
const when = (iso?: string | null) => whenOf(iso, true)
const counts = (e: DataExport) => Object.entries((e.counts ?? {}) as Record<string, number>).filter(([k, n]) => typeof n === 'number' && ['orders', 'contacts', 'conversations', 'campaigns'].includes(k)).map(([k, n]) => t(`billing.export.count.${k}`, { n: formatNumber(n, locale.value) }, n))
</script>

<template>
  <SettingsCard id="export" :title="t('billing.export.title')" :description="t('billing.export.sub')">
    <template #actions><UiHelp :title="t('help.billingExport.title')" :text="t('help.billingExport.body')" :href="helpUrl('billing-export', locale)" /><UiButton size="sm" variant="secondary" :loading="request.busy.value" :disabled="limited" @click="ask">{{ t('billing.export.request') }}</UiButton></template>

    <UiAlert v-if="limited" tone="warning" class="m-4">{{ t('billing.errors.export-limit') }}</UiAlert>
    <UiSkeleton v-if="loading && !list.length" class="m-4 h-16" />
    <UiErrorState v-else-if="failed" compact :message="t('billing.export.failed')" @retry="load()" />
    <p v-else-if="!list.length" class="px-4 py-3 text-caption text-muted">{{ t('billing.export.empty') }}</p>
    <ul v-else class="divide-y divide-line-soft">
      <li
        v-for="e in list" :id="`export-${e.id}`" :key="e.id"
        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-2.5"
        :class="marked === e.id ? 'bg-surface-selected' : ''"
      >
        <div class="min-w-0">
          <p class="flex flex-wrap items-center gap-2 font-medium">
            {{ when(e.created_at) }}
            <UiChip :tone="CHIP[exportTone(exportStatus(e))] ?? 'mute'">{{ t(`billing.export.status.${exportStatus(e)}`) }}</UiChip>
            <span v-if="marked === e.id" class="text-caption font-normal text-indigo-strong">{{ t('billing.export.fromEmail') }}</span>
          </p>
          <p class="text-caption text-muted">
            <template v-if="exportStatus(e) === 'ready'">{{ t('billing.export.until', { date: when(e.expires_at) }) }}<template v-if="e.size"> · <bdi dir="ltr">{{ fileSize(e.size, locale) }}</bdi></template><template v-if="counts(e).length"> · {{ counts(e).join(' · ') }}</template></template>
            <template v-else>{{ t(`billing.export.note.${exportStatus(e)}`) }}</template>
          </p>
        </div>
        <UiButton v-if="exportStatus(e) === 'ready'" size="sm" variant="secondary" :loading="downloading === e.id" @click="download(e)"><UiIcon name="download" :size="14" />{{ t('billing.export.download') }}</UiButton>
      </li>
    </ul>
  </SettingsCard>
</template>
