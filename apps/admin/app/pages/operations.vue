<script setup lang="ts">
import type { components } from '~/types/api'

/** Backups and releases (#426): without a shell, from the status files the server's scripts write. */
type Ops = components['schemas']['AdminOperations']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.operations')} · Trik admin` })

const ops = ref<Ops | null>(null)
const failed = ref(false)
onMounted(async () => {
  try {
    ops.value = (await adminCall(() => useAdminApi().GET('/admin/operations'))).data
  } catch {
    failed.value = true
  }
})

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const bytes = (n?: number | null) => (n == null ? '–' : n >= 1e9 ? `${(n / 1e9).toFixed(1)} GB` : n >= 1e6 ? `${(n / 1e6).toFixed(0)} MB` : `${Math.round(n / 1e3)} KB`)
const old = (iso: string | null | undefined, hours: number) => !iso || Date.now() - Date.parse(iso) > hours * 3_600_000
const took = (seconds: number | null) => {
  const d = drillDuration(seconds)
  return d ? t(`ops.${d.key}`, { m: d.m, s: d.s }) : '–'
}
const outcomeTone = (o: string) => (o === 'live' ? 'success' : o === 'unknown' ? 'neutral' : 'danger')
const drills = computed(() => (ops.value ? drillRows(ops.value) : []))
const mismatch = computed(() => !!ops.value?.release.running && !!ops.value.release.live && ops.value.release.running !== ops.value.release.live)
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.operations') }}</h1>
    <p class="mt-2 text-muted">{{ t('ops.sub') }}</p>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-if="!ops && !failed" class="mt-8" />

    <template v-if="ops">
      <!-- backups -->
      <section class="mt-6 rounded-2xl border border-line bg-white p-5">
        <div class="flex flex-wrap items-center gap-3">
          <h2 class="font-display text-lg font-bold">{{ t('ops.backups') }}</h2>
          <template v-if="ops.backups">
            <UiBadge v-if="ops.backups.stale" tone="danger">{{ t('ops.stale') }}</UiBadge>
            <UiBadge v-else :tone="ops.backups.ok ? 'success' : 'danger'">{{ ops.backups.ok ? t('ops.ok') : t('ops.problem') }}</UiBadge>
            <span class="ms-auto text-sm text-muted">{{ t('ops.checked', { when: ago(ops.backups.checked_at) }) }}</span>
          </template>
        </div>
        <p v-if="!ops.backups" class="mt-3 text-sm text-muted">{{ t('ops.noBackups') }}</p>
        <template v-else>
          <ul v-if="ops.backups.problems.length" role="alert" class="mt-3 list-inside list-disc text-sm text-danger">
            <li v-for="p in ops.backups.problems" :key="p" dir="ltr">{{ p }}</li>
          </ul>
          <p class="mt-3 text-sm" :class="ops.backups.wal_archive_failing || (ops.backups.wal_archive_lag_seconds ?? 0) > 300 ? 'text-danger' : 'text-muted'">
            {{ ops.backups.wal_archive_failing ? t('ops.walFailing') : t('ops.walLag', { s: ops.backups.wal_archive_lag_seconds ?? '–' }) }}
          </p>
          <div class="mt-3 grid gap-3 md:grid-cols-2">
            <div v-for="r in ops.backups.repos" :key="r.repo" class="rounded-xl bg-paper p-4 text-sm">
              <p class="flex flex-wrap items-center gap-2 font-semibold">
                <span>{{ t(`ops.repo.${r.kind}`, { n: r.repo }) }} <span class="font-normal text-muted">· {{ t('ops.count', { n: r.backups }) }}</span></span>
                <UiBadge v-if="repoHealth(r.ok)" :tone="repoHealth(r.ok)!.tone">{{ t(`ops.${repoHealth(r.ok)!.key}`) }}</UiBadge>
              </p>
              <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                <dt class="text-muted">{{ t('ops.full') }}</dt>
                <dd :class="old(r.last_full?.at, 24 * 8) ? 'text-danger' : ''">{{ ago(r.last_full?.at) }}<template v-if="r.last_full"> · {{ bytes(r.last_full.stored_bytes) }} · {{ r.last_full.seconds }} s</template></dd>
                <dt class="text-muted">{{ t('ops.diff') }}</dt>
                <dd :class="old(r.last_diff?.at ?? r.last_full?.at, 26) ? 'text-danger' : ''">{{ ago(r.last_diff?.at) }}<template v-if="r.last_diff"> · {{ bytes(r.last_diff.stored_bytes) }} · {{ r.last_diff.seconds }} s</template></dd>
                <dt class="text-muted">{{ t('ops.dbSize') }}</dt>
                <dd>{{ bytes(r.last_diff?.size_bytes ?? r.last_full?.size_bytes) }}</dd>
              </dl>
            </div>
          </div>
        </template>
      </section>

      <!-- restore drills, one row per repository (#352) -->
      <section class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('ops.drills') }}</h2>
        <p class="mt-1 text-sm text-muted">{{ t('ops.drillsHint') }}</p>
        <p v-if="!drills.length" class="mt-3 text-sm text-muted">{{ t('ops.noDrills') }}</p>
        <table v-else class="mt-3 w-full text-start text-sm">
          <thead class="text-muted">
            <tr>
              <th scope="col" class="py-2 pe-4 text-start font-medium">{{ t('ops.drillRepo') }}</th>
              <th scope="col" class="py-2 pe-4 text-start font-medium">{{ t('ops.drillLast') }}</th>
              <th scope="col" class="py-2 pe-4 text-start font-medium">{{ t('ops.drillTook') }}</th>
              <th scope="col" class="py-2 text-start font-medium">{{ t('ops.drillResult') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-line border-t border-line">
            <tr v-for="d in drills" :key="d.repo">
              <th scope="row" class="py-3 pe-4 text-start font-semibold">{{ t(`ops.repo.${d.kind}`, { n: d.repo }) }}</th>
              <td class="py-3 pe-4" :title="d.at ?? undefined">{{ d.at ? ago(d.at) : '–' }}</td>
              <td class="py-3 pe-4">{{ took(d.seconds) }}</td>
              <td class="py-3">
                <div class="flex flex-wrap items-center gap-2">
                  <UiBadge :tone="drillResult(d).tone">{{ t(`ops.${drillResult(d).key}`) }}</UiBadge>
                  <UiBadge v-if="d.due" tone="warning">{{ t('ops.drillDue') }}</UiBadge>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <!-- releases -->
      <section class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('ops.releases') }}</h2>
        <dl class="mt-3 grid grid-cols-3 gap-3 text-sm">
          <div class="rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.live') }}</dt><dd class="mt-1 font-mono text-lg font-semibold" dir="ltr">{{ ops.release.live ?? '–' }}</dd></div>
          <div class="rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.previous') }}</dt><dd class="mt-1 font-mono text-lg" dir="ltr">{{ ops.release.previous ?? '–' }}</dd></div>
          <div class="rounded-xl bg-paper p-3"><dt class="text-muted">{{ t('ops.running') }}</dt><dd class="mt-1 font-mono text-lg" :class="mismatch ? 'text-danger' : ''" dir="ltr">{{ ops.release.running ?? '–' }}</dd></div>
        </dl>
        <p v-if="mismatch" role="alert" class="mt-2 text-sm text-danger">{{ t('ops.mismatch') }}</p>
        <ul class="mt-4 divide-y divide-line text-sm">
          <li v-for="(h, i) in ops.release.history" :key="i" class="py-3">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-mono font-semibold" dir="ltr">{{ h.tag }}</span>
              <span v-if="h.from" class="text-muted" dir="ltr">← {{ h.from }}</span>
              <UiBadge :tone="outcomeTone(h.outcome)">{{ t(`ops.outcome.${h.outcome}`) }}</UiBadge>
              <span class="ms-auto text-muted">{{ ago(h.at) }}<template v-if="h.seconds !== null"> · {{ h.seconds }} s</template></span>
            </div>
            <p v-if="h.migrations.length" class="mt-1 text-xs text-muted">{{ t('ops.migrations', { n: h.migrations.length }) }}</p>
            <ul v-if="h.migrations.length" class="mt-1 font-mono text-xs" dir="ltr"><li v-for="m in h.migrations" :key="m">{{ m }}</li></ul>
          </li>
          <li v-if="!ops.release.history.length" class="py-3 text-muted">{{ t('ops.noDeploys') }}</li>
        </ul>
      </section>
    </template>
  </div>
</template>
