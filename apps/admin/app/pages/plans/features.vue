<script setup lang="ts">
import type { LimitName, MatrixPlan } from '~/components/PlanMatrix.vue'

/**
 * Plans and features (H23): which plans include each feature sold by plan, and the plans' limits. Before saving it says
 * what current customers gain and lose; a plan that loses a feature asks what those customers keep. Ticks are one
 * change; each plan's limits are their own (a new version of that plan), saved right after.
 */
const LIMITS = ['included_orders', 'seats', 'numbers', 'daily_broadcast_limit'] as const
type Matrix = { plans: { key?: string; name?: string; name_ar?: string; workspaces?: number; limits?: Partial<Record<LimitName, number>> | null }[]; features: { feature?: string; plans?: string[]; needs?: string[]; version?: string }[]; everyone: string[]; not_sold: string[] }
const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
const desk = useDesk()
useHead({ title: () => `${t('pf.title')} · Trik HQ` })

const data = ref<Matrix | null>(null)
const ticks = ref<Record<string, string[]>>({})
const limits = ref<Record<string, Record<LimitName, string>>>({})
const loading = ref(true)
const failed = ref(false)
const plans = computed<MatrixPlan[]>(() => (data.value?.plans ?? []).map((p) => ({ key: p.key!, workspaces: p.workspaces ?? 0, limits: p.limits ? { included_orders: p.limits.included_orders ?? 0, seats: p.limits.seats ?? 0, numbers: p.limits.numbers ?? 0, daily_broadcast_limit: p.limits.daily_broadcast_limit ?? 0 } : null })))
const rows = computed(() => (data.value?.features ?? []).map((f) => ({ feature: f.feature!, plans: f.plans ?? [], needs: f.needs ?? [] })))
function show(m: Matrix) {
  data.value = m
  w.setPlans(m.plans)
  reset()
}
function reset() {
  ticks.value = Object.fromEntries(rows.value.map((r) => [r.feature, [...r.plans]]))
  limits.value = Object.fromEntries(plans.value.filter((p) => p.limits).map((p) => [p.key, Object.fromEntries(LIMITS.map((n) => [n, String(p.limits![n])])) as Record<LimitName, string>]))
}
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  try {
    show((await adminCall(() => api.GET('/admin/features/plans'))).data)
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
const mayChange = computed(() => session.can('platform.plans.manage'))

const filters = reactive({ q: '', area: '' })
const areas = computed(() => groupByArea(rows.value).map((g) => ({ value: g.id, label: t(`ff.areas.${g.id}`) })))
const shown = computed(() => {
  const q = filters.q.trim().toLocaleLowerCase()
  return rows.value.filter((r) => (!q || r.feature.includes(q) || w.name(r.feature).toLocaleLowerCase().includes(q)) && (!filters.area || featureArea(r.feature) === filters.area))
})

function tick(feature: string, plan: string, on: boolean) {
  const now = ticks.value[feature] ?? []
  ticks.value = { ...ticks.value, [feature]: on ? [...now, plan] : now.filter((p) => p !== plan) }
}
function limit(plan: string, name: LimitName, value: string) {
  limits.value = { ...limits.value, [plan]: { ...limits.value[plan]!, [name]: value } }
}
const changes = computed(() => matrixChanges(rows.value, ticks.value))
const read = (v: string) => { const s = toWesternDigits(v).replace(/[\s,٬]/g, ''); return /^\d{1,9}$/.test(s) ? Number(s) : null }
const limitChanges = computed(() => plans.value.flatMap((p) => LIMITS.flatMap((name) => {
  if (!p.limits) return []
  const to = read(limits.value[p.key]?.[name] ?? '')
  return to === p.limits[name] ? [] : [{ plan: p.key, name, from: p.limits[name], to, workspaces: p.workspaces }]
})))
const outOfRange = (name: LimitName, v: number | null) => v === null || v < PLAN_BOUNDS[name][0] || v > PLAN_BOUNDS[name][1]
const invalid = computed(() => limitChanges.value.filter((c) => outOfRange(c.name, c.to)).map((c) => `${c.plan}.${c.name}`))
const total = computed(() => changes.value.length + limitChanges.value.length)
// never under somebody's unsaved ticks: the API compares with what is there now when they save
useLive('features', () => load('quiet'), { when: () => total.value === 0 })
const losing = computed(() => changes.value.some((c) => !c.included))

const keep = ref('renewal')
const keeps = computed(() => (['renewal', 'forever', 'lock'] as const).map((k) => ({ value: k, label: t(`pf.keep.${k}`) })))
const body = computed(() => ({ changes: changes.value, ...(losing.value ? { keep: keep.value as 'renewal' } : {}) }))
/** A feature added to a plan without what it needs: said with the names, and the way out is a tick. */
const words = (p: ApiProblem) => (p.code === 'feature-needs' && p.needs?.length ? t('pf.needsOff', { list: p.needs.map((n) => w.name(n.feature)).join(t('states.listSep')) }) : w.explain(p))
const effect = useFeaturePreview(() => (changes.value.length && mayChange.value ? JSON.stringify(body.value) : null), () => adminCall(() => api.POST('/admin/features/plans/preview', { body: body.value })), words)

const reason = ref('')
const saving = ref(false)
const error = ref<string | null>(null)
const canSave = computed(() => total.value > 0 && !invalid.value.length && reason.value.trim().length >= 3 && (!changes.value.length || effect.ready.value))
const said = (e: unknown) => (e instanceof ApiError ? words(e.problem) ?? (e.status === 0 || e.status >= 500 ? t('actions.unsure') : null) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic') : t('errors.generic'))
async function save() {
  if (!canSave.value || saving.value) return
  saving.value = true
  error.value = null
  const why = reason.value.trim()
  const byPlan = new Map<string, Partial<Record<LimitName, number>>>()
  const [sent, ticked] = [body.value, changes.value.length > 0]
  // the versions this matrix shows: a feature changed by someone else since is not overwritten
  const versions = Object.fromEntries((data.value?.features ?? []).filter((f) => f.version && sent.changes.some((c) => c.feature === f.feature)).map((f) => [f.feature!, f.version!]))
  for (const c of limitChanges.value) byPlan.set(c.plan, { ...byPlan.get(c.plan), [c.name]: c.to! })
  let saved = 0
  try {
    if (ticked) {
      if (!(await effect.confirm())) return void (error.value = t('ff.effect.moved'))
      await adminCall(() => api.PUT('/admin/features/plans', { body: { ...sent, reason: why, expected_versions: versions } }))
      saved++
    }
    for (const [plan, body] of byPlan) {
      await adminCall(() => api.PATCH('/admin/billing/plans/{plan}', { params: { path: { plan } }, body: { ...body, reason: why } }))
      saved++
    }
    reason.value = ''
    useToast().success(t('pf.saved'))
    await load()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'feature-changed') {
      // the matrix as it is now, with this person's ticks put back on it: they look, and save again
      const keptLimits = limits.value
      const said = e.problem.feature ? t('pf.changed', { feature: w.name(e.problem.feature) }) : t('pf.changedSome')
      await load()
      for (const c of sent.changes) if (rows.value.some((r) => r.feature === c.feature) && (ticks.value[c.feature] ?? []).includes(c.plan) !== c.included) tick(c.feature, c.plan, c.included)
      limits.value = keptLimits
      return void (error.value = said)
    }
    error.value = saved ? t('pf.partly', { why: said(e) }) : said(e)
    // what was saved is saved: show it, and keep only what is still to do
    if (saved) {
      const [keptTicks, keptLimits] = [ticks.value, limits.value]
      await load()
      ticks.value = keptTicks
      limits.value = keptLimits
    }
  } finally {
    saving.value = false
  }
}
const names = (keys: string[]) => keys.map(w.name).join(t('states.listSep'))
</script>

<template>
  <UiFrame :title="t('pf.title')">
    <template #topbar><HqSub>{{ t('pf.sub') }}</HqSub><UiButton v-if="mayChange" class="ms-auto" size="sm" variant="secondary" to="/plans">{{ t('pf.prices') }}</UiButton></template>
    <HqFilterBar :label="t('ff.filters')">
      <UiSearchField v-model="filters.q" class="w-full md:w-72" :label="t('ff.search')" :placeholder="t('ff.search')" />
      <HqFilter v-model="filters.area" :label="t('ff.area')" :options="areas" />
      <template v-if="total" #end><UiChip tone="warn">{{ t('pf.unsaved', { n: w.num(total) }, total) }}</UiChip></template>
    </HqFilterBar>

    <UiErrorState v-if="failed && !data" :message="t('states.error.list')" :retrying="loading" @retry="load" />
    <div v-else-if="!data" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="table" :rows="10" :columns="5" /></div>
    <template v-else>
      <div class="flex flex-col gap-4 px-gutter py-5">
        <UiAlert v-if="!mayChange">{{ t('pf.readOnly') }}</UiAlert>
        <UiAlert v-if="!rows.length">{{ t('pf.noneByPlan') }}</UiAlert>
        <PlanMatrix :plans="plans" :rows="shown" :ticks="ticks" :limits="limits" :invalid="invalid" :may-change="mayChange" @tick="tick" @limit="limit" />
        <p class="text-caption text-muted">{{ t('pf.hint') }}</p>
        <div class="grid gap-4 md:grid-cols-2">
          <HqCard :title="t('pf.everyone')"><p class="text-caption text-muted">{{ t('pf.everyoneBody', { n: w.num(data.everyone.length) }, data.everyone.length) }}</p><p v-if="data.everyone.length" class="mt-1.5">{{ names(data.everyone) }}</p></HqCard>
          <HqCard :title="t('pf.notSold')"><p class="text-caption text-muted">{{ t('pf.notSoldBody', { n: w.num(data.not_sold.length) }, data.not_sold.length) }}</p>
            <ul v-if="data.not_sold.length" class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1"><li v-for="k in data.not_sold" :key="k"><NuxtLink :to="`/features/${k}`" class="text-indigo hover:underline">{{ w.name(k) }}</NuxtLink></li></ul></HqCard>
        </div>
        <PlanMatrixSave
          v-if="!desk && mayChange" v-model:reason="reason" v-model:keep="keep" :changes="changes" :limit-changes="limitChanges" :losing="losing" :keeps="keeps" :keep-as="losing ? keep : 'lock'" :effect="effect.effect.value" :previewing="effect.busy.value" :preview-failed="effect.failed.value" :preview-why="effect.why.value" :saving="saving"
          :can-save="canSave" :error="error" :total="total" @again="effect.again()" @save="save" @discard="reset"
        />
      </div>
    </template>
    <template v-if="desk && data && mayChange" #aside>
      <div class="flex flex-col gap-3 p-3.5">
        <PlanMatrixSave
          v-model:reason="reason" v-model:keep="keep" :changes="changes" :limit-changes="limitChanges" :losing="losing" :keeps="keeps" :keep-as="losing ? keep : 'lock'" :effect="effect.effect.value" :previewing="effect.busy.value" :preview-failed="effect.failed.value" :preview-why="effect.why.value" :saving="saving"
          :can-save="canSave" :error="error" :total="total" @again="effect.again()" @save="save" @discard="reset"
        />
      </div>
    </template>
  </UiFrame>
</template>
