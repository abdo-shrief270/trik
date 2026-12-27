<script setup lang="ts">
import type { Feature, StepRow } from '~/utils/features'

/**
 * One feature (H22): who gets it (one state at a time), the rollout, its needs, what sellers without it see, and its
 * history. The result and why come first; nothing is saved before the preview says how many workspaces it touches, and
 * every change takes a reason and a fresh code. Actions that apply at once (picks, pause, roll back, moving a step, the
 * emergency off) have their own dialog; the form's changes are saved together.
 */
const { t } = useI18n()
const route = useRoute()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
const desk = useDesk()
const key = computed(() => String(route.params.feature))
const f = ref<Feature | null>(null)
const form = ref<FeatureForm | null>(null)
useHead({ title: () => `${w.name(key.value)} · Trik HQ` })
const loading = ref(true)
const failed = ref<'missing' | 'failed' | null>(null)

function show(next: Feature) {
  // an action beside the form (a pick, a pause) must not throw away what is being typed in it, and what someone else
  // changed meanwhile must not be put back by it: only the fields touched here stay
  const fresh = featureForm(next, toCairoInput)
  form.value = f.value && form.value ? rebaseForm(featureForm(f.value, toCairoInput), fresh, form.value) : fresh
  f.value = next
  if (allPaused.value === undefined) readPause()
}
// "pause all releases" holds this feature's dates too: the feature's own answer does not say it
const allPaused = ref<string | null | undefined>(undefined)
async function readPause() {
  allPaused.value = null
  try { allPaused.value = (await adminCall(() => api.GET('/admin/features/releases'))).data.releases_paused_at ?? null } catch { /* a step that waits says so itself */ }
}
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  if (!quiet) failed.value = null
  try {
    show((await adminCall(() => api.GET('/admin/features/{feature}', { params: { path: { feature: key.value } } }))).data)
  } catch (e) {
    if (!quiet) failed.value = e instanceof ApiError && e.code === 'unknown-feature' ? 'missing' : 'failed'
  } finally {
    loading.value = false
  }
}
useLive('features', () => load('quiet'))
onMounted(() => { load(); w.loadPlans() })

const mayChange = computed(() => session.can('platform.flags.manage'))
const { dialog, explain, preview, emergency, pause, rollback, pick, move, cancel, change } = useFeatureActions(show)
const steps = computed(() => rolloutSteps(f.value?.changes))
const target = computed(() => (f.value ? rollbackTarget(steps.value, f.value.percent) : null))
const offChange = computed(() => f.value?.changes?.find((c) => c.state === 'off' && (c.status === 'scheduled' || c.status === 'held')) ?? null)
/** Scheduled changes that aren't percent steps: a new state on a date. */
const waiting = computed(() => (f.value?.changes ?? []).filter((c) => (c.status === 'scheduled' || c.status === 'held') && typeof c.percent !== 'number' && c.id !== offChange.value?.id))
const nextLine = computed(() => (f.value?.next_change ? t(f.value.next_change.held ? 'ff.nextHeld' : 'ff.next', { what: w.nextChange(f.value, f.value.changes) }) : ''))

// ---------- the form ----------
const states = computed(() => [...FEATURE_STATES, 'default' as const].map((s) => ({ value: s, label: t(s === 'default' ? 'ff.where.default' : `ff.where.${s}`), hint: s === 'default' ? t(`ff.stateHint.default_${f.value?.config ?? 'none'}`) : t(`ff.stateHint.${s}`) })))
const timings = computed(() => (['now', 'date', 'steps'] as const).filter((x) => x !== 'steps' || (form.value && hasPercent(form.value.state))).map((x) => ({ value: x, label: t(`ff.timing.${x}`) })))
watch(() => form.value?.state, (s) => { if (s && form.value?.timing === 'steps' && !hasPercent(s)) form.value.timing = 'now' })
const stageOptions = computed(() => ['', ...STAGES].map((s) => ({ value: s, label: t(`ff.stages.${s || 'none'}`) })))
const viewOptions = computed(() => SELLER_VIEWS.map((v) => ({ value: v, label: t(`ff.viewLong.${v}`), hint: t(`ff.viewCard.${v}`) })))
function tick(plan: string, on: boolean) {
  form.value!.plans = on ? [...new Set([...form.value!.plans, plan])] : form.value!.plans.filter((p) => p !== plan)
}
function addRow() {
  form.value!.steps.push({ percent: '', at: '' })
}
const setStep = (i: number, patch: Partial<StepRow>) => { form.value!.steps[i] = { ...form.value!.steps[i]!, ...patch } }

const draft = computed(() => (f.value && form.value ? featureChange(f.value, form.value, fromCairoInput) : { changes: [], body: {}, problems: [] }))
const removed = computed(() => (f.value && form.value ? plansRemoved(f.value, form.value) : []))
const reason = ref('')
const withNeeds = ref(false)
const saving = ref(false)
const error = ref<string | null>(null)

// the preview: asked again when the change or the feature itself is another one, and once more right before saving
const wanted = computed(() => ({ ...draft.value.body, ...(withNeeds.value ? { with_needs: true } : {}) }))
const effect = useFeaturePreview(
  () => (mayChange.value && draft.value.changes.length && !draft.value.problems.length && !removed.value.length ? JSON.stringify([wanted.value, f.value && ruleMark(f.value), f.value?.picks?.map((p) => p.workspace_id)]) : null),
  () => preview(key.value, wanted.value, false), explain,
)
const needs = computed(() => effect.effect.value?.needs ?? [])
const canSave = computed(() => mayChange.value && draft.value.changes.length > 0 && !draft.value.problems.length && !removed.value.length && reason.value.trim().length >= 3 && effect.ready.value && (!needs.value.length || withNeeds.value))
/** What the numbers alone don't say about this change. */
const notes = computed(() => {
  const dated = !!draft.value.body.at || !!draft.value.body.steps?.some((s) => s.at)
  return [
    ...(dated && f.value?.paused_at ? [t('ff.save.held')] : dated && allPaused.value ? [t('ff.save.heldAll')] : []),
    ...(dated && draft.value.changes.some((c) => c === 'stage' || c === 'seller_view' || c === 'expected_at') ? [t('ff.save.labelsNow')] : []),
  ]
})

function discard() {
  form.value = featureForm(f.value!, toCairoInput)
  withNeeds.value = false
  error.value = null
}
async function save() {
  if (!canSave.value || saving.value) return
  saving.value = true
  error.value = null
  // what is sent is what was on screen when Save was pressed, however long the code takes
  const feature = key.value
  const sent = JSON.parse(JSON.stringify(form.value)) as FeatureForm
  const body = { ...wanted.value, reason: reason.value.trim(), expected_version: f.value!.version }
  try {
    try {
      if (!(await effect.confirm())) {
        error.value = t('ff.effect.moved')
        return
      }
    } catch (e) {
      error.value = (e instanceof ApiError ? explain(e.problem) ?? e.problem.detail : null) ?? t('ff.effect.failed')
      return
    }
    const next = (await adminCall(() => api.PATCH('/admin/features/{feature}', { params: { path: { feature } }, body }))).data
    // typed on while it was being saved: that stays
    form.value = rebaseForm(sent, featureForm(next, toCairoInput), form.value!)
    f.value = next
    reason.value = ''
    withNeeds.value = false
    useToast().success(t('ff.done.saved', { feature: w.name(next.feature) }))
  } catch (e) {
    // someone changed it since this page read it: shown as it is now, with what was edited here still in the form
    const now = e instanceof ApiError ? featureNow(e.problem) : null
    if (now) {
      if (now.feature === key.value) show(now)
      error.value = t('ff.effect.edited', { now: w.standing(now) })
    }
    else if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) error.value = t('actions.unsure')
    else error.value = e instanceof ApiError ? explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic') : t('errors.generic')
  } finally {
    saving.value = false
  }
}

const saveBox = useTemplateRef<HTMLElement>('saveBox')
function toSave() {
  const reasonBox = saveBox.value?.querySelector<HTMLElement>('textarea')
  ;(reasonBox ?? saveBox.value)?.scrollIntoView({ block: 'center' })
  reasonBox?.focus({ preventScroll: true })
}

const side = computed(() => ({
  f: f.value!, changes: draft.value.changes, problems: draft.value.problems, effect: effect.effect.value, previewing: effect.busy.value, previewFailed: effect.failed.value, previewWhy: effect.why.value, notes: notes.value,
  removed: removed.value, mayChange: mayChange.value, saving: saving.value, canSave: canSave.value, error: error.value,
}))

const more = (feature: string) => (feature === key.value ? undefined : `/features/${feature}`)
const relatedTone = (s: string) => (s === 'off' ? 'mute' : s === 'default' ? 'warn' : 'ok')
const relations = computed(() => [
  { id: 'needs', title: t('ff.needs.featureNeeds', { feature: w.name(key.value) }), rows: (f.value?.needs_detail ?? []) as unknown as { feature: string; state: string; on: number }[] },
  { id: 'neededBy', title: t('ff.needs.neededBy'), rows: (f.value?.needed_by_detail ?? []) as unknown as { feature: string; state: string; on: number }[] },
])
const historyColumns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('audit.when'), class: 'unstacked:whitespace-nowrap text-muted' },
  { id: 'actor', label: t('audit.who') },
  { id: 'action', label: t('ff.historyChange'), primary: true },
  { id: 'reason', label: t('actions.reason') },
])
const allHistory = ref(false)
const history = computed(() => (f.value?.history ?? []).slice(0, allHistory.value ? undefined : 8).map((h, i) => ({ ...h, id: `${h.at}-${i}` })))
const goFull = () => change(f.value!, { title: t('ff.steps.fullTitle'), description: t('ff.steps.fullBody'), submit: t('ff.steps.full'), body: () => ({ percent: 100 }) })
const addStep = () => change(f.value!, { title: t('ff.steps.add'), description: t('ff.steps.addBody'), date: t('rel.newDate'), percent: { min: Math.max(f.value!.percent, ...steps.value.map((s) => s.percent).filter((p) => p < 100), 0) }, body: ({ at, percent }) => ({ percent, at }) })
const turnOffOn = () => change(f.value!, { title: t('ff.offOn.title'), description: t('ff.offOn.body'), submit: t('ff.offOn.set'), date: t('ff.offOn.date'), body: ({ at }) => ({ state: 'off', at }) })
</script>

<template>
  <UiFrame>
    <template #topbar>
      <UiButton icon="arrowStart" :label="t('ff.title')" variant="ghost" size="sm" to="/features" class="max-md:-ms-1.5" />
      <div class="min-w-0 flex-1">
        <h1 class="flex flex-wrap items-center gap-x-2 gap-y-1 font-display text-h1 font-bold">{{ w.name(key) }}
          <span class="flex flex-wrap items-center gap-1.5 text-body font-normal"><HqCode :value="key" /><template v-if="f"><UiChip v-if="f.stage" :tone="stageTone(f.stage)">{{ w.stage(f.stage) }}</UiChip><UiChip :tone="f.emergency_at ? 'bad' : 'mute'">{{ [w.where(f), ...(hasPercent(f.state) && steps.length > 1 ? [t('ff.inSteps')] : [])].join(' · ') }}</UiChip></template></span>
        </h1>
        <p class="text-caption text-muted">{{ t(`ff.areas.${featureArea(key)}`) }}</p>
      </div>
      <UiButton v-if="f && mayChange && (f.paused_at || f.next_change)" size="sm" variant="secondary" @click="pause(f)">{{ t(f.paused_at ? 'ff.pause.resume' : 'ff.pause.pause') }}</UiButton>
    </template>

    <UiProblemState v-if="failed === 'missing'" kind="not-found" :title="t('ff.missing')" :body="t('ff.missingBody')"><UiButton variant="secondary" to="/features">{{ t('ff.title') }}</UiButton></UiProblemState>
    <UiErrorState v-else-if="failed && !f" :message="t('ff.failed')" :retrying="loading" @retry="load" />
    <div v-else-if="!f || !form" class="px-gutter py-5"><HqDetailSkeleton /></div>
    <template v-else>
      <HqStrip v-if="f.emergency_at" tone="danger">
        <strong class="font-semibold">{{ t('ff.where.stopped') }}</strong> · {{ t('ff.since', { when: w.when(f.emergency_at) }) }}<template v-if="f.emergency_reason"> · <span dir="auto">“{{ f.emergency_reason }}”</span></template>
        <template v-if="mayChange" #action><UiButton size="sm" variant="secondary" @click="emergency(f)">{{ t('ff.emergency.lift') }}</UiButton></template>
      </HqStrip>
      <HqStrip v-else :tone="f.on ? 'info' : 'neutral'" data-test="feature-result">
        <strong class="font-semibold">{{ t('ff.onOf', { n: w.num(f.on), w: w.num(f.workspaces) }, f.workspaces ?? 0) }}</strong> {{ nextLine }}
      </HqStrip>
      <HqStrip v-if="allPaused" tone="warning" icon="clock">{{ t('rel.pausedSince', { when: w.when(allPaused) }) }}</HqStrip>
      <HqStrip v-if="f.paused_at" tone="warning" icon="clock">{{ t('ff.pausedSince', { when: w.when(f.paused_at) }) }}<template v-if="f.paused_reason"> · <span dir="auto">“{{ f.paused_reason }}”</span></template></HqStrip>

      <div class="flex flex-col gap-4 px-gutter py-5">
        <!-- who gets it -->
        <HqCard :title="t('ff.gets')" :sub="t('ff.getsSub')">
          <HqChoices v-model="form.state" :label="t('ff.gets')" :options="states.filter((s) => s.value !== 'default')" :cols="4" :disabled="!mayChange" />
          <div class="mt-2.5"><HqChoices v-model="form.state" :label="t('ff.where.default')" :options="states.filter((s) => s.value === 'default')" :disabled="!mayChange" /></div>
          <div class="mt-4 grid gap-x-6 gap-y-5 md:grid-cols-2">
            <fieldset v-if="form.state === 'plans'" :disabled="!mayChange">
              <legend class="mb-2 font-medium">{{ t('ff.plans') }}</legend>
              <div class="flex flex-col gap-2.5">
                <div v-for="p in w.plans.value" :key="p.key" class="flex items-baseline gap-2">
                  <UiCheckbox :model-value="form.plans.includes(p.key)" :label="w.plan(p.key)" :disabled="!mayChange" @update:model-value="(on: boolean) => tick(p.key, on)" />
                  <span class="text-caption text-muted">{{ w.workspaces(p.workspaces) }}</span>
                </div>
              </div>
              <NuxtLink to="/plans/features" class="mt-3 inline-block text-caption font-medium text-indigo hover:underline">{{ t('ff.seePlans') }}</NuxtLink>
              <UiAlert v-if="removed.length" tone="warning" class="mt-3">{{ t('ff.removedPlan', { plans: w.planList(removed) }) }}<template #action><UiButton size="sm" variant="secondary" to="/plans/features">{{ t('pf.title') }}</UiButton></template></UiAlert>
            </fieldset>
            <div>
              <h3 class="mb-2 font-medium">{{ t('ff.picks.title') }} <span class="text-caption font-normal text-muted">{{ t('ff.picks.sub') }}</span></h3>
              <UiAlert v-if="picksIgnored(f)" tone="warning" class="mb-3" data-test="picks-ignored">{{ t(`ff.picks.no.${picksIgnored(f)}`) }}</UiAlert>
              <ul v-if="f.picks?.length" class="mb-2.5 flex flex-wrap gap-2">
                <li v-for="p in f.picks" :key="p.workspace_id" class="inline-flex max-w-full items-center gap-1 rounded-control border border-indigo-soft bg-indigo-soft py-1 ps-2.5 text-caption font-medium text-indigo-strong" :class="mayChange ? 'pe-1' : 'pe-2.5'" :title="p.reason">
                  <NuxtLink :to="`/workspaces/${p.workspace_id}?tab=features`" class="min-w-0 truncate hover:underline"><bdi>{{ p.name }}</bdi></NuxtLink><span v-if="p.lab">· {{ t('states.lab') }}</span>
                  <button v-if="mayChange" type="button" class="relative grid size-6 shrink-0 place-items-center rounded-chip hit-44 hover:bg-indigo/10" :aria-label="t('ff.picks.removeTitle', { workspace: p.name })" @click="pick(f, { id: p.workspace_id!, name: p.name! }, true)"><UiIcon name="x" :size="12" /></button>
                </li>
              </ul>
              <p v-else class="mb-2.5 text-caption text-muted">{{ t('ff.picks.none') }}</p>
              <HqWorkspaceFind v-if="mayChange" :label="t('ff.picks.find')" hide-label :taken="(f.picks ?? []).map((p) => p.workspace_id!)" @pick="(ws) => pick(f!, ws)" />
              <p class="mt-2 text-caption text-muted">{{ t('ff.picks.hint') }}</p>
            </div>
          </div>
        </HqCard>

        <!-- rollout and schedule -->
        <HqCard :title="t('ff.rollout')" :sub="hasPercent(f.state) ? t('ff.rolloutSub') : undefined">
          <ol v-if="steps.length" class="grid gap-2.5" :class="steps.length === 4 ? 'md:grid-cols-2 xl:grid-cols-4' : 'md:grid-cols-3'">
            <li v-for="(s, i) in steps" :key="s.id" class="rounded-card border p-3" :class="s.status === 'running' ? 'border-indigo bg-surface-selected' : 'border-line'">
              <p class="flex items-center justify-between gap-2 text-caption text-muted">{{ t('ff.steps.n', { n: w.num(i + 1) }) }}<UiChip :tone="{ done: 'ok', running: 'info', scheduled: 'mute', held: 'warn' }[s.status] as 'ok'">{{ t(`ff.steps.${s.status}`) }}</UiChip></p>
              <p class="mt-1 text-h2 font-semibold"><bdi>{{ w.percent(s.percent) }}</bdi></p>
              <p v-if="s.state" class="text-caption font-medium">{{ w.change({ state: s.state, plans: s.plans }) }}</p>
              <p class="text-caption">{{ s.status === 'running' ? t('ff.since', { when: w.when(s.at) }) : w.when(s.at) }}</p>
              <p v-if="s.idle" class="text-caption text-warning">{{ t('ff.steps.idle') }}</p>
              <p v-if="mayChange && (s.status === 'scheduled' || s.status === 'held')" class="mt-2 flex gap-2">
                <UiButton size="sm" variant="secondary" @click="move({ ...f!.changes!.find((c) => c.id === s.id)!, feature: key }, undefined, f?.version)">{{ t('rel.move') }}</UiButton>
                <UiButton size="sm" variant="ghost" @click="cancel({ ...f!.changes!.find((c) => c.id === s.id)!, feature: key }, f?.version)">{{ t('rel.cancel') }}</UiButton>
              </p>
            </li>
          </ol>
          <ul v-if="waiting.length" class="mt-2.5 divide-y divide-line-soft rounded-card border border-line">
            <li v-for="c in waiting" :key="c.id" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 px-3 py-2.5">
              <UiIcon name="calendar" :size="14" class="text-muted" /><span class="font-medium">{{ w.change(c) }}</span><span class="text-caption text-muted">{{ w.when(c.at) }}</span><UiChip v-if="c.status === 'held'" tone="warn">{{ t('ff.held') }}</UiChip>
              <span v-if="mayChange" class="ms-auto flex gap-2"><UiButton size="sm" variant="secondary" @click="move({ ...c, feature: key }, undefined, f?.version)">{{ t('rel.move') }}</UiButton><UiButton size="sm" variant="ghost" @click="cancel({ ...c, feature: key }, f?.version)">{{ t('rel.cancel') }}</UiButton></span>
            </li>
          </ul>
          <div v-if="mayChange && hasPercent(f.state) && steps.length" class="mt-3 flex flex-wrap items-center gap-2">
            <UiButton v-if="target !== null" size="sm" variant="secondary" @click="rollback(f, target)"><UiIcon name="undo" :size="14" />{{ t('ff.rollback.title', { p: w.percent(target) }) }}</UiButton>
            <UiButton v-if="f.percent < 100" size="sm" variant="secondary" @click="goFull">{{ t('ff.steps.full') }}</UiButton>
            <UiButton v-if="f.percent < 100" size="sm" variant="ghost" class="text-indigo" @click="addStep"><UiIcon name="plus" :size="14" />{{ t('ff.steps.add') }}</UiButton>
          </div>

          <div v-if="mayChange" :class="steps.length || waiting.length ? 'mt-4 border-t border-line pt-4' : ''">
            <h3 class="mb-2 font-medium">{{ t('ff.timing.title') }}</h3>
            <UiSegmented v-model="form.timing" :label="t('ff.timing.title')" :options="timings" />
            <div v-if="form.timing === 'date'" class="mt-3 max-w-64"><HqDateTimeField v-model="form.at" :label="t('rel.newDate')" :hint="t('when.cairo')" /></div>
            <div v-else-if="form.timing === 'steps'" class="mt-3 flex flex-col gap-2.5">
              <div v-for="(s, i) in form.steps" :key="i" class="flex items-end gap-2">
                <div class="w-24"><UiInput :model-value="s.percent" :label="t('ff.steps.stepPercent', { n: w.num(i + 1) })" suffix="%" inputmode="numeric" dir="ltr" @update:model-value="(v) => setStep(i, { percent: v ?? '' })" /></div>
                <div class="min-w-0 flex-1 md:max-w-60"><HqDateTimeField :model-value="s.at" :label="t(i ? 'ff.steps.stepAt' : 'ff.steps.firstAt')" @update:model-value="(v) => setStep(i, { at: v ?? '' })" /></div>
                <UiButton v-if="form.steps.length > 1" icon="x" :label="t('ff.steps.remove', { n: w.num(i + 1) })" variant="ghost" @click="form.steps.splice(i, 1)" />
              </div>
              <div><UiButton v-if="form.steps.length < 10" size="sm" variant="ghost" class="text-indigo" @click="addRow"><UiIcon name="plus" :size="14" />{{ t('ff.steps.addRow') }}</UiButton></div>
            </div>
            <p class="mt-2 text-caption text-muted">{{ t(form.timing === 'steps' ? 'ff.timing.stepsHint' : 'ff.timing.hint') }}</p>
          </div>

          <div class="mt-4 grid items-end gap-4 border-t border-line pt-4 sm:grid-cols-2">
            <UiSelect v-model="form.stage" :label="t('ff.stageLabel')" :options="stageOptions" :disabled="!mayChange" />
            <div>
              <p class="font-medium">{{ t('ff.offOn.title') }}</p>
              <p class="mt-1 flex min-h-9 flex-wrap items-center gap-2">{{ offChange ? w.when(offChange.at) : t('ff.offOn.never') }}
                <template v-if="mayChange"><template v-if="offChange"><UiButton size="sm" variant="secondary" @click="move({ ...offChange, feature: key }, undefined, f?.version)">{{ t('rel.move') }}</UiButton><UiButton size="sm" variant="ghost" @click="cancel({ ...offChange, feature: key }, f?.version)">{{ t('rel.cancel') }}</UiButton></template>
                  <UiButton v-else-if="f.state !== 'off'" size="sm" variant="secondary" @click="turnOffOn">{{ t('ff.offOn.set') }}</UiButton></template>
              </p>
            </div>
          </div>
        </HqCard>

        <!-- needs -->
        <HqCard v-if="relations.some((r) => r.rows.length)" :title="t('ff.needs.title')">
          <div class="grid gap-x-6 gap-y-4 md:grid-cols-2">
            <div v-for="r in relations.filter((x) => x.rows.length)" :key="r.id">
              <h3 class="text-caption font-medium text-muted">{{ r.title }}</h3>
              <ul class="divide-y divide-line-soft">
                <li v-for="n in r.rows" :key="n.feature" class="flex items-center justify-between gap-3 py-2">
                  <span class="min-w-0"><NuxtLink :to="more(n.feature)" class="font-medium text-indigo hover:underline">{{ w.name(n.feature) }}</NuxtLink> <HqCode :value="n.feature" /></span>
                  <span class="text-end"><UiChip :tone="relatedTone(n.state)">{{ t(n.state === 'default' ? 'ff.short.default' : `ff.where.${n.state}`) }}</UiChip><span class="block text-caption text-muted">{{ t('ff.onFor', { n: w.num(n.on) }) }}</span></span>
                </li>
              </ul>
            </div>
          </div>
          <p class="mt-2 text-caption text-muted">{{ t('ff.needs.hint') }}</p>
        </HqCard>

        <!-- what sellers see without it -->
        <HqCard :title="t('ff.without')" :sub="t('ff.withoutSub', { n: w.num((f.workspaces ?? 0) - (f.on ?? 0)) }, (f.workspaces ?? 0) - (f.on ?? 0))">
          <HqChoices v-model="form.seller_view" :label="t('ff.without')" :options="viewOptions" :cols="3" :disabled="!mayChange">
            <template v-for="v in SELLER_VIEWS" :key="v" #[`more-${v}`]>
              <span class="mt-2 inline-flex items-center gap-1.5 rounded-control border border-line bg-surface-page px-2 py-1 text-caption text-muted" aria-hidden="true">{{ v === 'hidden' ? t('ff.viewDemo') : w.name(key) }}<UiIcon v-if="v === 'locked'" name="lock" :size="12" /><UiChip v-if="v === 'coming_soon'">{{ t('ui.feature.soon') }}</UiChip></span>
            </template>
          </HqChoices>
          <div v-if="form.seller_view === 'coming_soon'" class="mt-3 max-w-64"><HqDateTimeField v-model="form.expected_at" :label="t('ff.expected')" :hint="t('ff.expectedHint')" :disabled="!mayChange" /></div>
          <p class="mt-3 text-caption text-muted">{{ t('ff.withoutHint') }}</p>
        </HqCard>

        <div v-if="!desk" ref="saveBox" class="flex scroll-mt-4 flex-col gap-4"><FeatureSide v-model:reason="reason" v-model:with-needs="withNeeds" v-bind="side" @save="save" @discard="discard" @again="effect.again()" @emergency="emergency(f!)" /></div>

        <!-- history -->
        <HqCard :title="t('ff.history')" flush>
          <template v-if="session.can('platform.audit.view')" #end><NuxtLink :to="{ path: '/audit', query: { target_type: 'feature', target_id: key } }" class="text-caption font-medium text-indigo hover:underline">{{ t('users.sec.allInAudit') }}</NuxtLink></template>
          <UiEmptyState v-if="!history.length" compact :title="t('ff.noHistory')" />
          <div v-else class="min-w-0">
            <HqTable :caption="t('ff.history')" :columns="historyColumns" :rows="history" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :title="w.action(row.action ?? '')" :end="w.when(row.at)" :lines="[[row.actor?.split('@')[0], row.workspace_id && f.picks?.find((p) => p.workspace_id === row.workspace_id)?.name], row.reason && `“${row.reason}”`]" /></template>
              <template #cell-at="{ row }">{{ w.when(row.at) }}</template>
              <template #cell-actor="{ row }"><HqPerson :name="row.actor" /></template>
              <template #cell-action="{ row }">{{ w.action(row.action ?? '') }}<NuxtLink v-if="row.workspace_id" :to="`/workspaces/${row.workspace_id}?tab=features`" class="ms-1.5 text-caption text-indigo hover:underline">{{ f.picks?.find((p) => p.workspace_id === row.workspace_id)?.name ?? t('audit.targets.workspace') }}</NuxtLink></template>
              <template #cell-reason="{ row }"><span v-if="row.reason" class="break-words"><bdi>“{{ row.reason }}”</bdi></span><span v-else class="text-muted">–</span></template>
            </HqTable>
          </div>
          <template #footer>{{ t('ff.historyCount', { n: w.num(f.history?.length ?? 0) }, f.history?.length ?? 0) }}<button v-if="!allHistory && (f.history?.length ?? 0) > 8" type="button" class="ms-2 font-medium text-indigo hover:underline" @click="allHistory = true">{{ t('ff.historyAll') }}</button></template>
        </HqCard>
      </div>

      <UiBottomBar v-if="!desk && draft.changes.length && mayChange" :label="t('ff.save.title')">
        <template #note>{{ t('ff.save.changes', { n: w.num(draft.changes.length) }, draft.changes.length) }}</template>
        <UiButton variant="secondary" @click="discard">{{ t('ui.discard') }}</UiButton>
        <!-- the count and the reason are further down: until they are there, this goes to them instead of being a dead button -->
        <UiButton v-if="canSave || saving" :loading="saving" @click="save">{{ t('ui.save') }}</UiButton>
        <UiButton v-else @click="toSave">{{ t('ff.save.review') }}</UiButton>
      </UiBottomBar>
    </template>

    <template v-if="desk && f && form" #aside><div class="flex flex-col gap-3 p-3.5"><FeatureSide v-model:reason="reason" v-model:with-needs="withNeeds" v-bind="side" @save="save" @discard="discard" @again="effect.again()" @emergency="emergency(f!)" /></div></template>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load" />
  </UiFrame>
</template>
