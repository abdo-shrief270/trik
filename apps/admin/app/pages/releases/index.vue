<script setup lang="ts">
import type { CalendarEntry } from '~/components/ReleaseCalendar.vue'
import type { Feature, FeatureChange } from '~/utils/features'

/**
 * Releases (H24): when features change, not when code ships. A calendar or a list, moving a release (drag it, or the
 * panel), releasing it now, cancelling it, and "pause all releases". Dates are read by the API at their minute, so a
 * release runs even when the scheduler is down.
 */
type Releases = { releases_paused_at?: string | null; releases: FeatureChange[]; stopped: { feature?: string; at?: string }[] }
const { t, locale } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
const wide = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('rel.title')} · Trik HQ` })

const today = cairoDay(new Date())
const from = ref(calendarWeeks(addDays(today, -7))[0]![0]!)
const weeks = computed(() => calendarWeeks(from.value))
const last = computed(() => weeks.value.at(-1)!.at(-1)!)
const data = ref<Releases | null>(null)
const loading = ref(true)
const failed = ref(false)
let run = 0
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  const mine = ++run
  if (!quiet) loading.value = true
  try {
    // the weeks on screen and what comes after them, in one answer (the API gives at most 120 days)
    const res = await adminCall(() => api.GET('/admin/features/releases', { params: { query: { from: fromCairoInput(`${from.value}T00:00`)!, to: fromCairoInput(`${addDays(from.value, 119)}T00:00`)! } } }))
    if (mine !== run) return
    data.value = res.data
    if (from.value <= today) useHqCounts().set('releases', upcoming.value.length)
    failed.value = false
  } catch {
    if (mine === run && !quiet) failed.value = true
  } finally {
    if (mine === run) loading.value = false
  }
}
useLive('features', () => load('quiet'))
onMounted(() => { load(); w.loadPlans() })
watch(from, load)

const filters = reactive({ feature: '', stage: '', who: '' })
const waits = (r: FeatureChange) => r.status === 'scheduled' || r.status === 'held'
const upcoming = computed(() => (data.value?.releases ?? []).filter(waits))
const shown = computed(() => (data.value?.releases ?? []).filter((r) => (!filters.feature || r.feature === filters.feature) && (!filters.stage || (r.stage ?? 'none') === filters.stage)
  && (!filters.who || (filters.who === 'percent' ? !r.state : r.state === filters.who))))
const entries = computed<CalendarEntry[]>(() => [
  ...shown.value.map((r) => ({ id: r.id, feature: r.feature!, at: r.at, change: r })),
  ...(data.value?.stopped ?? []).filter((s) => s.at && (!filters.feature || s.feature === filters.feature)).map((s) => ({ id: `stop:${s.feature}`, feature: s.feature!, at: s.at!, stopped: true })),
])
const later = computed(() => shown.value.filter((r) => waits(r) && cairoDay(r.at) > last.value))
const featureOptions = computed(() => [...new Set((data.value?.releases ?? []).map((r) => r.feature!))].map((k) => ({ value: k, label: w.name(k) })))
const stageOptions = computed(() => STAGES.map((s) => ({ value: s, label: t(`ff.stages.${s}`) })))
const whoOptions = computed(() => [{ value: 'percent', label: t('rel.percentStep') }, ...FEATURE_STATES.map((s) => ({ value: s, label: t(`ff.where.${s}`) }))])
const view = ref('calendar')
const views = computed(() => [{ value: 'calendar', label: t('rel.calendar') }, { value: 'list', label: t('rel.list') }])

// the list: by day, what is coming first; the phone starts here
const listKind = ref('upcoming')
const listed = computed(() => (listKind.value === 'done' ? shown.value.filter((r) => !waits(r)).reverse() : shown.value.filter(waits)))
const days = computed(() => [...byCairoDay(listed.value).entries()])
const kinds = computed(() => [{ id: 'upcoming', label: t('rel.upcoming'), count: shown.value.filter(waits).length }, { id: 'done', label: t('rel.done'), count: shown.value.filter((r) => !waits(r)).length }])
const dayTitle = (d: string) => (d === today ? t('when.today') : new Intl.DateTimeFormat(intlLocale(locale.value), { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${d}T12:00:00Z`)))

// the panel: one release and the feature it changes
const picked = ref<CalendarEntry | null>(null)
const panel = ref(false)
const feature = ref<Feature | null>(null)
const featureFailed = ref(false)
async function pick(e: CalendarEntry) {
  picked.value = e
  panel.value = true
  feature.value = null
  featureFailed.value = false
  try {
    const res = (await adminCall(() => api.GET('/admin/features/{feature}', { params: { path: { feature: e.feature } } }))).data
    if (picked.value?.id === e.id) feature.value = res
  } catch {
    if (picked.value?.id === e.id) featureFailed.value = true
  }
}
const pickRow = (r: FeatureChange) => pick({ id: r.id, feature: r.feature!, at: r.at, change: r })
const { dialog, explain, preview, seen, move, cancel } = useFeatureActions(
  () => { picked.value = null; panel.value = false; load() },
  (now) => { if (picked.value?.feature === now.feature) feature.value = now },
)
/** The version the open panel shows; a release dragged on the calendar has none, and the dialog reads it. */
const versionOf = (e: CalendarEntry) => (feature.value?.feature === e.feature ? feature.value.version : undefined)
const mayChange = computed(() => session.can('platform.flags.manage'))
const asChange = (e: CalendarEntry) => ({ ...e.change!, feature: e.feature })
/** Dropped on another day: the same hour there. The dialog still asks for the reason, and the date can be corrected. */
const drop = (e: CalendarEntry, day: string) => move(asChange(e), `${day}T${toCairoInput(e.at).slice(11)}`, versionOf(e))
function releaseNow(e: CalendarEntry) {
  const c = e.change!
  const held = c.status === 'held'
  const send = seen({ feature: e.feature, version: versionOf(e) })
  dialog.value = {
    title: t('rel.nowTitle', { feature: w.name(e.feature), what: w.change(c) }), description: t(held ? 'rel.nowHeld' : 'rel.nowBody', { when: w.when(c.at) }), submit: t('rel.now'),
    // held back: nothing turns on or off by moving it, and the description says so
    tellNeeds: true,
    preview: held ? undefined : () => preview(e.feature, { ...(c.state ? { state: c.state } : {}), ...(c.plans?.length ? { plans: c.plans } : {}), ...(typeof c.percent === 'number' ? { percent: c.percent } : {}) }, false),
    run: async ({ reason }) => {
      // the release's own date becomes now (a minute ahead: the API takes no moment that has passed)
      await send((expected_version) => adminCall(() => api.PATCH('/admin/features/{feature}/changes/{change}', { params: { path: { feature: e.feature, change: c.id } }, body: { at: new Date(Date.now() + 60_000).toISOString(), reason, expected_version } })))
      useToast().success(t(held ? 'rel.nowHeldDone' : 'rel.nowDone', { feature: w.name(e.feature) }))
      picked.value = null
      panel.value = false
      await load()
    },
  }
}
function pauseAll() {
  const paused = !!data.value?.releases_paused_at
  dialog.value = {
    title: t(paused ? 'rel.resumeAll' : 'rel.pauseAll'), description: t(paused ? 'rel.resumeAllBody' : 'rel.pauseAllBody'), danger: !paused,
    run: async ({ reason }) => {
      await adminCall(() => (paused ? api.POST('/admin/features/releases/resume', { body: { reason } }) : api.POST('/admin/features/releases/pause', { body: { reason } })))
      useToast().success(t(paused ? 'rel.resumedAll' : 'rel.pausedAll'))
      await load()
    },
  }
}
const scheduling = ref(false)

// what is worth knowing before it runs, from the feature's own answer
const checks = computed(() => {
  const f = feature.value
  if (!f) return []
  const needs = (f.needs_detail ?? []) as unknown as { feature: string; on: number }[]
  return [
    ...(f.emergency_at ? [{ ok: false, text: t('rel.check.stopped') }] : []),
    ...(f.paused_at || data.value?.releases_paused_at ? [{ ok: false, text: t('rel.check.paused') }] : []),
    ...needs.map((n) => ({ ok: n.on > 0, text: t(n.on > 0 ? 'rel.check.needOn' : 'rel.check.needOff', { feature: w.name(n.feature), n: w.num(n.on) }) })),
    ...(f.emergency_at || f.paused_at || needs.length || data.value?.releases_paused_at ? [] : [{ ok: true, text: t('rel.check.clear') }]),
  ]
})
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('rel.title')" :aside-label="t('rel.one')">
    <template #topbar>
      <HqSub>{{ data ? t('rel.sub', { n: w.num(upcoming.length) }) : t('when.cairo') }}</HqSub>
      <div class="ms-auto flex flex-wrap items-center gap-2">
        <UiSegmented v-if="wide" v-model="view" :label="t('rel.view')" :options="views" size="sm" />
        <template v-if="mayChange && data">
          <UiButton size="sm" :variant="data.releases_paused_at ? 'secondary' : 'danger-quiet'" @click="pauseAll">{{ t(data.releases_paused_at ? 'rel.resumeAll' : 'rel.pauseAll') }}</UiButton>
          <UiButton size="sm" data-schedule-release @click="scheduling = true"><UiIcon name="plus" :size="14" />{{ t('rel.schedule') }}</UiButton>
        </template>
      </div>
    </template>
    <HqStrip v-if="data?.releases_paused_at" tone="warning" icon="clock">{{ t('rel.pausedSince', { when: w.when(data.releases_paused_at) }) }}</HqStrip>

    <HqFilterBar :label="t('ff.filters')">
      <template v-if="wide">
        <UiButton icon="arrowStart" :label="t('rel.earlier')" size="sm" variant="secondary" @click="from = addDays(from, -42)" />
        <p class="font-semibold">{{ t('rel.range', { from: formatDate(`${from}T12:00:00Z`, locale, 'medium', 'UTC'), to: formatDate(`${last}T12:00:00Z`, locale, 'medium', 'UTC') }) }}</p>
        <UiButton icon="arrowEnd" :label="t('rel.laterWeeks')" size="sm" variant="secondary" @click="from = addDays(from, 42)" />
        <UiButton size="sm" variant="secondary" @click="from = calendarWeeks(addDays(today, -7))[0]![0]!">{{ t('when.today') }}</UiButton>
      </template>
      <UiFilterChips v-if="!wide || view === 'list'" v-model="listKind" :label="t('rel.view')" :chips="kinds" />
      <HqFilter v-model="filters.feature" :label="t('ff.cols.feature')" :options="featureOptions" />
      <HqFilter v-model="filters.stage" :label="t('ff.stage')" :options="stageOptions" />
      <HqFilter v-model="filters.who" :label="t('rel.who')" :options="whoOptions" />
      <template v-if="wide && view === 'calendar'" #end>
        <ul class="flex gap-3"><li v-for="[k, c] in [['done', 'bg-dusk'], ['scheduled', 'bg-indigo'], ['stopped', 'bg-danger']]" :key="k" class="inline-flex items-center gap-1.5"><span class="size-2 rounded-pill" :class="c" aria-hidden="true" />{{ t(`rel.legend.${k}`) }}</li></ul>
      </template>
    </HqFilterBar>

    <UiErrorState v-if="failed && !data" :message="t('states.error.list')" :retrying="loading" @retry="load" />
    <div v-else-if="!data" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="table" :rows="8" /></div>
    <div v-else class="flex flex-col gap-4 md:px-gutter md:py-5" :class="loading ? 'opacity-55' : ''">
      <template v-if="wide && view === 'calendar'">
        <div class="overflow-hidden rounded-card border border-line">
          <ReleaseCalendar :weeks="weeks" :entries="entries" :today="today" :current="picked?.id" :may-move="mayChange" @pick="pick" @move="drop" />
          <p class="border-t border-line px-4 py-3 text-caption text-muted">{{ t('rel.dragHint') }}</p>
        </div>
        <HqCard v-if="later.length" :title="t('rel.later')" flush>
          <ul class="divide-y divide-line-soft">
            <li v-for="r in later" :key="r.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5">
              <span class="font-semibold">{{ w.name(r.feature!) }}</span><HqCode :value="r.feature!" /><span>{{ w.change(r) }}</span><span class="ms-auto text-muted">{{ w.when(r.at) }}</span><HqPerson :name="r.created_by" />
              <UiButton size="sm" variant="ghost" class="text-indigo" @click="pickRow(r)">{{ t('rel.move') }}</UiButton>
            </li>
          </ul>
        </HqCard>
      </template>
      <UiEmptyState v-else-if="!listed.length" icon="calendar" :title="t(listKind === 'done' ? 'rel.noneDone' : 'rel.none')" :body="t('rel.noneBody')" />
      <div v-else class="md:overflow-hidden md:rounded-card md:border md:border-line">
        <section v-for="[d, rows] in days" :key="d">
          <h2 class="border-b border-line bg-surface-page px-gutter py-2 text-caption font-semibold text-muted">{{ dayTitle(d) }}</h2>
          <ul>
            <li v-for="r in rows" :key="r.id" class="border-b border-line-soft">
              <button type="button" class="flex min-h-11 w-full items-center gap-3 border-s-2 px-gutter py-2.5 text-start hover:bg-surface-hover" :class="[picked?.id === r.id ? 'bg-surface-selected' : '', r.status === 'held' ? 'border-warning' : waits(r) ? 'border-indigo' : 'border-line']" @click="pickRow(r)">
                <span class="min-w-0 flex-1"><span class="block font-semibold">{{ w.name(r.feature!) }}</span><span class="block text-caption text-muted">{{ [w.change(r), ...(r.stage ? [w.stage(r.stage)] : []), t(`rel.status.${r.status}`)].join(' · ') }}</span></span>
                <span class="shrink-0 text-end text-caption text-muted">{{ w.when(r.at) }}</span>
              </button>
            </li>
          </ul>
        </section>
      </div>
    </div>

    <template v-if="picked" #aside>
      <UiEndPanel :title="picked.stopped ? w.name(picked.feature) : t('rel.entry', { feature: w.name(picked.feature), what: w.change(picked.change!) })" @close="picked = null">
        <template #subtitle><span class="flex flex-wrap gap-1.5"><HqCode :value="picked.feature" /><UiChip v-if="picked.change?.stage" :tone="stageTone(picked.change.stage)">{{ w.stage(picked.change.stage) }}</UiChip><UiChip :tone="picked.stopped ? 'bad' : picked.change!.status === 'held' ? 'warn' : 'mute'">{{ picked.stopped ? t('ff.where.stopped') : t(`rel.status.${picked.change!.status}`) }}</UiChip></span></template>
        <UiEndPanelSection :title="t('rel.what')">
          <HqFacts>
            <HqFact :label="t('rel.when')" :value="w.when(picked.at)" />
            <template v-if="picked.change">
              <HqFact :label="t('rel.who')" :value="w.change(picked.change)" />
              <HqFact :label="t('rel.setBy')"><HqPerson :name="picked.change.created_by" plain /></HqFact>
              <HqFact v-if="picked.change.reason" :label="t('actions.reason')"><span dir="auto">“{{ picked.change.reason }}”</span></HqFact>
            </template>
            <template v-if="feature"><HqFact :label="t('rel.hasNow')" :value="t('ff.onOf', { n: w.num(feature.on), w: w.num(feature.workspaces) }, feature.workspaces ?? 0)" /><HqFact :label="t('rel.othersSee')" :value="t(`ff.viewLong.${feature.seller_view}`)" /></template>
          </HqFacts>
          <UiSkeleton v-if="!feature && !featureFailed" class="mt-2 h-4 w-32" />
        </UiEndPanelSection>
        <UiEndPanelSection v-if="checks.length && picked.change && waits(picked.change)" :title="t('rel.before')">
          <ul class="flex flex-col gap-2"><li v-for="c in checks" :key="c.text" class="flex items-start gap-2" :class="c.ok ? '' : 'text-warning'"><UiIcon :name="c.ok ? 'check' : 'alert'" :size="14" class="mt-1 shrink-0" /><span>{{ c.text }}</span></li></ul>
        </UiEndPanelSection>
        <div class="flex flex-wrap gap-2">
          <template v-if="mayChange && picked.change && waits(picked.change)">
            <UiButton size="sm" @click="move(asChange(picked), undefined, versionOf(picked))">{{ t('rel.move') }}</UiButton>
            <UiButton size="sm" variant="secondary" @click="releaseNow(picked)">{{ t('rel.now') }}</UiButton>
            <UiButton size="sm" variant="danger-quiet" @click="cancel(asChange(picked), versionOf(picked))">{{ t('rel.cancel') }}</UiButton>
          </template>
          <UiButton size="sm" variant="secondary" :to="`/features/${picked.feature}`">{{ t('ff.open') }}</UiButton>
        </div>
      </UiEndPanel>
    </template>
    <ReleaseSchedule v-if="scheduling" :paused="!!data?.releases_paused_at" @close="scheduling = false" @done="scheduling = false; load()" />
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
