<script setup lang="ts">
import type { components } from '~/types/api'

/** Backups and releases (#426): without a shell, from the status files the server's scripts write. */
type Ops = components['schemas']['AdminOperations']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.operations')} · Trik HQ` })

const ops = ref<Ops | null>(null)
const failed = ref(false)
const loading = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet'
  if (!quiet) loading.value = true
  if (!quiet) failed.value = false
  try {
    ops.value = (await adminCall(() => useAdminApi().GET('/admin/operations'))).data
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
// the health reading beside it: how many failed jobs are kept, and the queues for "before a release"
const health = ref<components['schemas']['AdminHealth'] | null>(null)
async function loadHealth() {
  try { health.value = (await adminCall(() => useAdminApi().GET('/admin/health'))).data } catch { /* the lines that need it say "not known" */ }
}
onMounted(loadHealth)
// backups and releases are files the server's scripts write: read again with the health's news, every minute
useLive('health', () => Promise.all([load('quiet'), loadHealth()]), { gap: 15_000 })

const { ago, when } = useWhen()
const session = useAdminSession()
const desk = useDesk()
const bytes = (n?: number | null) => (n == null ? '–' : humanBytes(n))
const num = (n: number) => formatCount(n, locale.value)
const old = (iso: string | null | undefined, hours: number) => !iso || Date.now() - Date.parse(iso) > hours * 3_600_000
const took = (seconds: number | null) => {
  const d = drillDuration(seconds)
  return d ? t(`ops.${d.key}`, { m: num(d.m), s: num(d.s) }) : '–'
}
const outcomeTone = (o: string) => (o === 'live' ? 'ok' : o === 'unknown' ? 'mute' : 'bad')
const drills = computed(() => (ops.value ? drillRows(ops.value) : []))
const mismatch = computed(() => !!ops.value?.release.running && !!ops.value.release.live && ops.value.release.running !== ops.value.release.live)
const drillColumns = computed<HqColumn[]>(() => [
  { id: 'repo', label: t('ops.drillRepo'), primary: true },
  { id: 'at', label: t('ops.drillLast') },
  { id: 'seconds', label: t('ops.drillTook') },
  { id: 'result', label: t('ops.drillResult') },
])
const repoColumns = computed<HqColumn[]>(() => [
  { id: 'repo', label: t('ops.drillRepo'), primary: true },
  { id: 'ok', label: t('workspaces.state') },
  { id: 'full', label: t('ops.full') },
  { id: 'diff', label: t('ops.diff') },
  { id: 'backups', label: t('ops.backupsN'), numeric: true },
])
const releaseColumns = computed<HqColumn[]>(() => [
  { id: 'tag', label: t('ops.release'), primary: true },
  { id: 'at', label: t('audit.when'), class: 'text-muted' },
  { id: 'migrations', label: t('ops.migrationsCol') },
])
const releases = computed(() => (ops.value?.release.history ?? []).map((h, i) => ({ ...h, id: String(i) })))
const shownMigrations = ref<string | null>(null)
const dbSize = computed(() => { const r = ops.value?.backups?.repos[0]; return r?.last_diff?.size_bytes ?? r?.last_full?.size_bytes ?? null })
</script>

<template>
  <UiFrame :title="t('nav.operations')">
    <template #topbar><HqSub>{{ t('ops.sub') }}</HqSub><UiButton v-if="ops" class="ms-auto" size="sm" variant="secondary" :loading="loading" @click="load(); loadHealth()"><UiIcon name="refresh" :size="14" />{{ t('health.refresh') }}</UiButton></template>

    <div class="flex flex-col gap-4 px-gutter py-5">
      <FailedJobs :watch="health?.failed_jobs_watch" @changed="loadHealth" />

      <UiErrorState v-if="failed && !ops" compact :message="t('states.error.operations')" :retrying="loading" @retry="load" />
      <HqDetailSkeleton v-else-if="!ops" />
      <template v-if="ops">
        <UiAlert v-if="failed" tone="warning">
          {{ t('states.stale') }}
          <template #action><UiButton size="sm" variant="secondary" :loading="loading" @click="load">{{ t('ui.error.retry') }}</UiButton></template>
        </UiAlert>

        <!-- backups -->
        <HqCard :title="t('ops.backups')" flush>
          <template v-if="ops.backups" #chips><UiChip v-if="ops.backups.stale" tone="bad">{{ t('ops.stale') }}</UiChip><UiChip v-else :tone="ops.backups.ok ? 'ok' : 'bad'">{{ ops.backups.ok ? t('ops.ok') : t('ops.problem') }}</UiChip></template>
          <template v-if="ops.backups" #sub>
            {{ t('ops.dbSize') }} <bdi>{{ bytes(dbSize) }}</bdi> · <span :class="ops.backups.wal_archive_failing || (ops.backups.wal_archive_lag_seconds ?? 0) > 300 ? 'font-semibold text-danger' : ''">{{ ops.backups.wal_archive_failing ? t('ops.walFailing') : t('ops.walLag', { s: ops.backups.wal_archive_lag_seconds == null ? '–' : num(ops.backups.wal_archive_lag_seconds) }) }}</span> · {{ t('ops.checked', { when: when(ops.backups.checked_at) }) }}
          </template>
          <UiEmptyState v-if="!ops.backups" compact icon="clock" :title="t('states.ops.noBackupsTitle')" :body="t('ops.noBackups')" />
          <template v-else>
            <HqStrip v-if="ops.backups.stale" tone="warning">{{ t('ops.staleBody', { when: ago(ops.backups.checked_at) }) }}<template #action><a :href="`${OPS_RUNBOOK}#backupsstale-backups-need-attention`" target="_blank" rel="noopener noreferrer" class="font-semibold underline underline-offset-2">{{ t('health.alerts.runbook') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></template></HqStrip>
            <div v-if="ops.backups.problems.length" class="p-3"><UiAlert tone="danger" :title="t('states.ops.problems')"><ul class="list-inside list-disc"><li v-for="p in ops.backups.problems" :key="p" class="break-words" dir="ltr">{{ p }}</li></ul></UiAlert></div>
            <div class="min-w-0">
              <HqTable :caption="t('ops.backups')" :columns="repoColumns" :rows="ops.backups.repos" row-key="repo" class="md:rounded-none md:border-0">
                <template #phone="{ row }"><HqRow :title="t(`ops.repo.${row.kind}`, { n: row.repo })" :lines="[`${t('ops.full')}: ${when(row.last_full?.at)}`, `${t('ops.diff')}: ${when(row.last_diff?.at)}`, `${t('ops.backupsN')}: ${num(row.backups)}`]"><template #end><UiChip v-if="repoHealth(row.ok)" :tone="chipOf(repoHealth(row.ok)!.tone)">{{ t(`ops.${repoHealth(row.ok)!.key}`) }}</UiChip></template></HqRow></template>
                <template #cell-repo="{ row }">{{ t(`ops.repo.${row.kind}`, { n: row.repo }) }}</template>
                <template #cell-ok="{ row }"><UiChip v-if="repoHealth(row.ok)" :tone="chipOf(repoHealth(row.ok)!.tone)">{{ t(`ops.${repoHealth(row.ok)!.key}`) }}</UiChip><span v-else class="text-muted">–</span></template>
                <template #cell-full="{ row }"><span :class="old(row.last_full?.at, 24 * 8) ? 'font-semibold text-danger' : ''">{{ when(row.last_full?.at) }}</span><span v-if="row.last_full" class="block text-caption text-muted"><bdi>{{ bytes(row.last_full.stored_bytes) }}</bdi><template v-if="row.last_full.seconds !== null"> · <bdi dir="ltr">{{ num(row.last_full.seconds) }} s</bdi></template></span></template>
                <template #cell-diff="{ row }"><span :class="old(row.last_diff?.at ?? row.last_full?.at, 26) ? 'font-semibold text-danger' : ''">{{ when(row.last_diff?.at) }}</span><span v-if="row.last_diff" class="block text-caption text-muted"><bdi>{{ bytes(row.last_diff.stored_bytes) }}</bdi><template v-if="row.last_diff.seconds !== null"> · <bdi dir="ltr">{{ num(row.last_diff.seconds) }} s</bdi></template></span></template>
                <template #cell-backups="{ row }">{{ num(row.backups) }}</template>
              </HqTable>
            </div>
          </template>
        </HqCard>

        <!-- restore drills, one row per repository (#352) -->
        <HqCard :title="t('ops.drills')" :sub="t('ops.drillsHint')" flush>
          <UiEmptyState v-if="!drills.length" compact icon="clock" :title="t('states.ops.noDrillsTitle')" :body="t('ops.noDrills')" />
          <div v-else class="min-w-0">
            <HqTable :caption="t('ops.drills')" :columns="drillColumns" :rows="drills" row-key="repo" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :title="t(`ops.repo.${row.kind}`, { n: row.repo })" :lines="[row.at && [when(row.at), took(row.seconds)]]"><UiChip :tone="chipOf(drillResult(row).tone)">{{ t(`ops.${drillResult(row).key}`) }}</UiChip><UiChip v-if="row.due" tone="warn">{{ t('ops.drillDue') }}</UiChip></HqRow></template>
              <template #cell-repo="{ row }">{{ t(`ops.repo.${row.kind}`, { n: row.repo }) }}</template>
              <template #cell-at="{ row }">{{ when(row.at) }}</template>
              <template #cell-seconds="{ row }">{{ took(row.seconds) }}</template>
              <template #cell-result="{ row }"><span class="inline-flex flex-wrap items-center gap-2"><UiChip :tone="chipOf(drillResult(row).tone)">{{ t(`ops.${drillResult(row).key}`) }}</UiChip><UiChip v-if="row.due" tone="warn">{{ t('ops.drillDue') }}</UiChip></span></template>
            </HqTable>
          </div>
        </HqCard>

        <!-- releases: what ran, never a button. Production changes only through a GitHub release -->
        <HqCard :title="t('ops.releases')" flush>
          <template #sub>{{ t('ops.running') }} <bdi class="font-mono" :class="mismatch ? 'font-semibold text-danger' : ''" dir="ltr">{{ ops.release.running ?? '–' }}</bdi></template>
          <div v-if="mismatch" class="p-3"><UiAlert tone="danger">{{ t('ops.mismatch') }}</UiAlert></div>
          <UiEmptyState v-if="!releases.length" compact :title="t('ops.noDeploys')" />
          <div v-else class="min-w-0">
            <HqTable :caption="t('ops.releases')" :columns="releaseColumns" :rows="releases" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :lines="[[when(row.at), row.seconds !== null && `${num(row.seconds)} s`]]"><template #title><bdi class="font-mono font-semibold" dir="ltr">{{ row.tag ?? '–' }}</bdi> <UiChip v-if="row.tag && row.tag === ops.release.live && row.outcome === 'live'" tone="ok">{{ t('ops.live') }}</UiChip><UiChip v-else-if="row.tag && row.tag === ops.release.previous && row.outcome === 'live'">{{ t('ops.previous') }}</UiChip><UiChip v-else :tone="outcomeTone(row.outcome)">{{ t(`ops.outcome.${row.outcome}`) }}</UiChip><span v-if="row.from" class="block text-caption font-normal text-muted" dir="ltr">← {{ row.from }}</span></template><template v-if="row.migrations.length"><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" :aria-expanded="shownMigrations === row.id" @click="shownMigrations = shownMigrations === row.id ? null : row.id">{{ t('ops.migrations', { n: num(row.migrations.length) }, row.migrations.length) }}</button>
                  <ul v-if="shownMigrations === row.id" class="mt-1 font-mono text-xs break-all" dir="ltr"><li v-for="m in row.migrations" :key="m">{{ m }}</li></ul></template>
                <span v-else class="text-muted">–</span></HqRow></template>
              <template #cell-tag="{ row }"><bdi class="font-mono font-semibold" dir="ltr">{{ row.tag ?? '–' }}</bdi> <UiChip v-if="row.tag && row.tag === ops.release.live && row.outcome === 'live'" tone="ok">{{ t('ops.live') }}</UiChip><UiChip v-else-if="row.tag && row.tag === ops.release.previous && row.outcome === 'live'">{{ t('ops.previous') }}</UiChip><UiChip v-else :tone="outcomeTone(row.outcome)">{{ t(`ops.outcome.${row.outcome}`) }}</UiChip><span v-if="row.from" class="block text-caption font-normal text-muted" dir="ltr">← {{ row.from }}</span></template>
              <template #cell-at="{ row }">{{ when(row.at) }}<span v-if="row.seconds !== null" class="block text-caption"><bdi dir="ltr">{{ num(row.seconds) }} s</bdi></span></template>
              <template #cell-migrations="{ row }">
                <template v-if="row.migrations.length"><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" :aria-expanded="shownMigrations === row.id" @click="shownMigrations = shownMigrations === row.id ? null : row.id">{{ t('ops.migrations', { n: num(row.migrations.length) }, row.migrations.length) }}</button>
                  <ul v-if="shownMigrations === row.id" class="mt-1 font-mono text-xs break-all" dir="ltr"><li v-for="m in row.migrations" :key="m">{{ m }}</li></ul></template>
                <span v-else class="text-muted">–</span>
              </template>
            </HqTable>
          </div>
          <template #footer>{{ t('ops.releasesHow') }}</template>
        </HqCard>
      </template>
      <OperationsSide v-if="!desk" :ops="ops" :health="health" :lab="session.can('platform.lab.run')" />
    </div>
    <template v-if="desk" #aside><div class="flex flex-col gap-3 p-3.5"><OperationsSide :ops="ops" :health="health" :lab="session.can('platform.lab.run')" /></div></template>
  </UiFrame>
</template>
