<script setup lang="ts">
import { shiftDay } from '../../analytics/utils/reports'

/** Time in the app (#278): today, and the last seven days as bars. From the app being open only: no keystrokes, screens or content. */
const props = withDefaults(defineProps<{ agent?: string }>(), { agent: undefined })
const { t, locale, day } = useReportText()
const { timeZone } = useWorkspaceSettings()
const today = computed(() => todayIn(timeZone.value))
const query = () => ({ from: shiftDay(today.value, -6), to: today.value })
const activity = useReportExtra(props.agent ? 'agent-activity' : 'my-activity', () => true, () => (props.agent
  ? useApi().GET('/team/activity', { params: { ...inWorkspace(), query: { ...query(), user_id: props.agent } } })
  : useApi().GET('/team/me/activity', { params: { ...inWorkspace(), query: query() } })), [() => props.agent])
const units = computed(() => ({ h: t('results.units.h'), min: t('results.units.min') }))
const days = computed(() => Array.from({ length: 7 }, (_, i) => {
  const d = shiftDay(today.value, i - 6)
  const row = activity.data.value?.data.find((r) => r.day === d) ?? null
  return { day: d, row, minutes: row?.active_minutes ?? 0, name: new Intl.DateTimeFormat(intlLocale(locale.value), { weekday: 'short', timeZone: 'UTC' }).format(new Date(`${d}T00:00:00Z`)) }
}))
const now = computed(() => days.value[6]!)
const most = computed(() => Math.max(1, ...days.value.map((d) => d.minutes)))
// today isn't over, and a day off is not a short day
const worked = computed(() => days.value.slice(0, 6).filter((d) => d.minutes > 0))
const average = computed(() => (worked.value.length ? worked.value.reduce((n, d) => n + d.minutes, 0) / worked.value.length : null))
const length = (m: number | null) => formatDuration(m, locale.value, units.value)
</script>

<template>
  <section v-if="activity.data.value" class="rounded-card border border-line bg-surface px-3.5 py-3" :aria-label="t('reports.live.time.title')">
    <h3 class="font-semibold">{{ t('reports.live.time.title') }}</h3>
    <ReportFacts class="mt-2" :items="[{ id: 'today', label: t('costs.meter.today'), value: now.row ? `${formatTime(now.row.first_seen_at, locale, timeZone)} – ${formatTime(now.row.last_seen_at, locale, timeZone)}` : '—', note: now.row ? length(now.minutes) : undefined }, { id: 'avg', label: t('reports.live.time.average'), value: length(average) }]" />
    <ol class="mt-3 grid grid-cols-7 gap-1.5" :aria-label="t('reports.live.time.days')">
      <li v-for="(d, i) in days" :key="d.day" class="text-center" :title="`${day(d.day)} · ${length(d.minutes)}`">
        <span class="flex h-10 items-end" aria-hidden="true"><span class="w-full rounded-[2px]" :class="i === 6 ? 'bg-indigo/50' : 'bg-indigo'" :style="{ height: `${d.minutes ? Math.max(6, (d.minutes / most) * 100) : 3}%` }" /></span>
        <span class="mt-1 block truncate text-micro text-muted">{{ d.name }}</span><span class="sr-only">{{ length(d.minutes) }}</span>
      </li>
    </ol>
  </section>
</template>
