<script setup lang="ts">
import type { components } from '~/types/api'

/** Backups and releases (#426): without a shell, from the status files the server's scripts write. */
type Ops = components['schemas']['AdminOperations']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.operations')} · Trik admin` })

const ops = ref<Ops | null>(null)
const failed = ref(false)
const loading = ref(false)
async function load() {
  loading.value = true
  failed.value = false
  try {
    ops.value = (await adminCall(() => useAdminApi().GET('/admin/operations'))).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const bytes = (n?: number | null) => (n == null ? '–' : humanBytes(n))
const num = (n: number) => formatCount(n, locale.value)
const old = (iso: string | null | undefined, hours: number) => !iso || Date.now() - Date.parse(iso) > hours * 3_600_000
const took = (seconds: number | null) => {
  const d = drillDuration(seconds)
  return d ? t(`ops.${d.key}`, { m: num(d.m), s: num(d.s) }) : '–'
}
const outcomeTone = (o: string) => (o === 'live' ? 'success' : o === 'unknown' ? 'neutral' : 'danger')
const drills = computed(() => (ops.value ? drillRows(ops.value) : []))
const mismatch = computed(() => !!ops.value?.release.running && !!ops.value.release.live && ops.value.release.running !== ops.value.release.live)
const drillColumns = computed<HqColumn[]>(() => [
  { id: 'repo', label: t('ops.drillRepo'), primary: true },
  { id: 'at', label: t('ops.drillLast') },
  { id: 'seconds', label: t('ops.drillTook') },
  { id: 'result', label: t('ops.drillResult') },
])
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.operations')" :subtitle="t('ops.sub')">
      <template v-if="ops" #actions>
        <UiButton size="sm" variant="secondary" :loading="loading" @click="load"><UiIcon name="refresh" :size="16" />{{ t('health.refresh') }}</UiButton>
      </template>
    </UiPageHeader>

    <UiCard v-if="failed && !ops"><UiErrorState compact :message="t('states.error.operations')" :retrying="loading" @retry="load" /></UiCard>
    <HqDetailSkeleton v-else-if="!ops" />

    <div v-if="ops" class="flex flex-col gap-4">
      <UiAlert v-if="failed" tone="warning">
        {{ t('states.stale') }}
        <template #action><UiButton size="sm" variant="secondary" :loading="loading" @click="load">{{ t('ui.error.retry') }}</UiButton></template>
      </UiAlert>

      <!-- backups -->
      <UiCard :title="t('ops.backups')" :description="ops.backups ? t('ops.checked', { when: ago(ops.backups.checked_at) }) : undefined">
        <template v-if="ops.backups" #actions>
          <UiBadge v-if="ops.backups.stale" tone="danger">{{ t('ops.stale') }}</UiBadge>
          <UiBadge v-else :tone="ops.backups.ok ? 'success' : 'danger'">{{ ops.backups.ok ? t('ops.ok') : t('ops.problem') }}</UiBadge>
        </template>
        <UiEmptyState v-if="!ops.backups" compact icon="clock" :title="t('states.ops.noBackupsTitle')" :body="t('ops.noBackups')" />
        <template v-else>
          <UiAlert v-if="ops.backups.problems.length" tone="danger" :title="t('states.ops.problems')" class="mb-3">
            <ul class="list-inside list-disc text-sm">
              <li v-for="p in ops.backups.problems" :key="p" class="break-words" dir="ltr">{{ p }}</li>
            </ul>
          </UiAlert>
          <p class="text-sm" :class="ops.backups.wal_archive_failing || (ops.backups.wal_archive_lag_seconds ?? 0) > 300 ? 'font-semibold text-danger' : 'text-muted'">
            {{ ops.backups.wal_archive_failing ? t('ops.walFailing') : t('ops.walLag', { s: ops.backups.wal_archive_lag_seconds == null ? '–' : num(ops.backups.wal_archive_lag_seconds) }) }}
          </p>
          <div class="mt-3 grid gap-3 md:grid-cols-2">
            <div v-for="r in ops.backups.repos" :key="r.repo" class="min-w-0 rounded-xl bg-paper p-4 text-sm">
              <p class="flex flex-wrap items-center gap-2 font-semibold">
                <span>{{ t(`ops.repo.${r.kind}`, { n: r.repo }) }} <span class="font-normal text-muted">· {{ t('ops.count', { n: num(r.backups) }) }}</span></span>
                <UiBadge v-if="repoHealth(r.ok)" :tone="repoHealth(r.ok)!.tone">{{ t(`ops.${repoHealth(r.ok)!.key}`) }}</UiBadge>
              </p>
              <dl class="mt-2 flex flex-col gap-1.5">
                <div class="flex flex-wrap justify-between gap-x-4">
                  <dt class="text-muted">{{ t('ops.full') }}</dt>
                  <dd class="min-w-0 text-end" :class="old(r.last_full?.at, 24 * 8) ? 'font-semibold text-danger' : ''">{{ ago(r.last_full?.at) }}<template v-if="r.last_full"> · {{ bytes(r.last_full.stored_bytes) }}<template v-if="r.last_full.seconds !== null"> · <bdi dir="ltr">{{ num(r.last_full.seconds) }} s</bdi></template></template></dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4">
                  <dt class="text-muted">{{ t('ops.diff') }}</dt>
                  <dd class="min-w-0 text-end" :class="old(r.last_diff?.at ?? r.last_full?.at, 26) ? 'font-semibold text-danger' : ''">{{ ago(r.last_diff?.at) }}<template v-if="r.last_diff"> · {{ bytes(r.last_diff.stored_bytes) }}<template v-if="r.last_diff.seconds !== null"> · <bdi dir="ltr">{{ num(r.last_diff.seconds) }} s</bdi></template></template></dd>
                </div>
                <div class="flex flex-wrap justify-between gap-x-4">
                  <dt class="text-muted">{{ t('ops.dbSize') }}</dt>
                  <dd class="min-w-0 text-end">{{ bytes(r.last_diff?.size_bytes ?? r.last_full?.size_bytes) }}</dd>
                </div>
              </dl>
            </div>
          </div>
        </template>
      </UiCard>

      <!-- restore drills, one row per repository (#352) -->
      <UiCard class="overflow-hidden" :title="t('ops.drills')" :description="t('ops.drillsHint')" flush>
        <UiEmptyState v-if="!drills.length" compact icon="clock" :title="t('states.ops.noDrillsTitle')" :body="t('ops.noDrills')" />
        <div v-else class="max-md:p-4">
          <UiTable :caption="t('ops.drills')" :columns="drillColumns" :rows="drills" row-key="repo" stack class="md:rounded-none md:border-0">
            <template #cell-repo="{ row }">{{ t(`ops.repo.${row.kind}`, { n: row.repo }) }}</template>
            <template #cell-at="{ row }"><span :title="row.at ?? undefined">{{ row.at ? ago(row.at) : '–' }}</span></template>
            <template #cell-seconds="{ row }">{{ took(row.seconds) }}</template>
            <template #cell-result="{ row }">
              <span class="inline-flex flex-wrap items-center justify-end gap-2">
                <UiBadge :tone="drillResult(row).tone">{{ t(`ops.${drillResult(row).key}`) }}</UiBadge>
                <UiBadge v-if="row.due" tone="warning">{{ t('ops.drillDue') }}</UiBadge>
              </span>
            </template>
          </UiTable>
        </div>
      </UiCard>

      <!-- releases -->
      <UiCard :title="t('ops.releases')">
        <dl class="grid gap-3 text-sm sm:grid-cols-3">
          <div class="min-w-0 rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.live') }}</dt><dd class="mt-1 font-mono text-title font-semibold break-all" dir="ltr">{{ ops.release.live ?? '–' }}</dd></div>
          <div class="min-w-0 rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.previous') }}</dt><dd class="mt-1 font-mono text-title break-all" dir="ltr">{{ ops.release.previous ?? '–' }}</dd></div>
          <div class="min-w-0 rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.running') }}</dt><dd class="mt-1 font-mono text-title break-all" :class="mismatch ? 'font-semibold text-danger' : ''" dir="ltr">{{ ops.release.running ?? '–' }}</dd></div>
        </dl>
        <UiAlert v-if="mismatch" tone="danger" class="mt-3">{{ t('ops.mismatch') }}</UiAlert>
        <ul class="mt-4 divide-y divide-line text-sm">
          <li v-for="(h, i) in ops.release.history" :key="i" class="py-3 last:pb-0">
            <div class="flex flex-wrap items-center gap-2">
              <span class="min-w-0 font-mono font-semibold break-all" dir="ltr">{{ h.tag }}</span>
              <span v-if="h.from" class="min-w-0 break-all text-muted" dir="ltr">← {{ h.from }}</span>
              <UiBadge :tone="outcomeTone(h.outcome)">{{ t(`ops.outcome.${h.outcome}`) }}</UiBadge>
              <span class="ms-auto text-muted">{{ ago(h.at) }}<template v-if="h.seconds !== null"> · <bdi dir="ltr">{{ num(h.seconds) }} s</bdi></template></span>
            </div>
            <p v-if="h.migrations.length" class="mt-1 text-caption text-muted">{{ t('ops.migrations', { n: num(h.migrations.length) }) }}</p>
            <ul v-if="h.migrations.length" class="mt-1 font-mono text-xs break-all" dir="ltr"><li v-for="m in h.migrations" :key="m">{{ m }}</li></ul>
          </li>
          <li v-if="!ops.release.history.length" class="py-3 text-muted last:pb-0">{{ t('ops.noDeploys') }}</li>
        </ul>
      </UiCard>
    </div>
  </UiPage>
</template>
