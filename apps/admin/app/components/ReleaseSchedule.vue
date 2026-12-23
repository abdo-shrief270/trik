<script setup lang="ts">
import type { Feature, FeatureChangeInput, FeatureEffect, FeatureState } from '~/utils/features'

/** Schedule a release (H24): which feature, who gets it, how much of it and when, with the count of workspaces it touches before it is saved. */
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const api = useAdminApi()
const w = useFeatureWords()
const open = ref(true)
watch(open, (v) => { if (!v) emit('close') })
const features = ref<Feature[]>([])
const failed = ref(false)
onMounted(async () => {
  w.loadPlans()
  try { features.value = (await adminCall(() => api.GET('/admin/features'))).data.features } catch { failed.value = true }
})
const form = reactive({ feature: '', state: 'everyone' as FeatureState, plans: [] as string[], percent: '100', at: '', reason: '' })
const withNeeds = ref(false)
const featureOptions = computed(() => groupByArea(features.value).flatMap((g) => g.rows).map((f) => ({ value: f.feature, label: `${w.name(f.feature)} · ${w.where(f)}` })))
const stateOptions = computed(() => FEATURE_STATES.map((s) => ({ value: s, label: t(`ff.where.${s}`) })))
const at = computed(() => fromCairoInput(form.at))
const atError = computed(() => (at.value && Date.parse(at.value) < Date.now() ? t('ff.problems.atPast') : undefined))
const percentOk = computed(() => !hasPercent(form.state) || (/^\d{1,3}$/.test(form.percent.trim()) && Number(form.percent) >= 1 && Number(form.percent) <= 100))
const body = computed<FeatureChangeInput | null>(() => {
  if (!form.feature || !at.value || atError.value || !percentOk.value || (form.state === 'plans' && !form.plans.length)) return null
  return { state: form.state, at: at.value, ...(form.state === 'plans' ? { plans: [...form.plans] } : {}), ...(hasPercent(form.state) ? { percent: Number(form.percent) } : {}), ...(withNeeds.value ? { with_needs: true } : {}) }
})
const effect = ref<FeatureEffect | null>(null)
const previewing = ref(false)
const previewFailed = ref(false)
const why = ref<string | null>(null)
let run = 0
let timer: ReturnType<typeof setTimeout> | undefined
watch(() => JSON.stringify([form.feature, body.value]), () => {
  clearTimeout(timer)
  const mine = ++run
  effect.value = null
  previewFailed.value = false
  if (!body.value) { previewing.value = false; return }
  previewing.value = true
  timer = setTimeout(async () => {
    try {
      const res = await adminCall(() => api.POST('/admin/features/{feature}/preview', { params: { path: { feature: form.feature } }, body: body.value! }))
      if (mine === run) effect.value = res.data
    } catch (e) {
      if (mine !== run) return
      previewFailed.value = true
      why.value = e instanceof ApiError ? w.explain(e.problem) ?? e.problem.detail ?? null : null
    } finally {
      if (mine === run) previewing.value = false
    }
  }, 400)
})
onBeforeUnmount(() => clearTimeout(timer))
const busy = ref(false)
const error = ref<string | null>(null)
const ready = computed(() => !!body.value && !previewFailed.value && form.reason.trim().length >= 3 && (!effect.value?.needs?.length || withNeeds.value))
async function save() {
  if (!ready.value || busy.value) return
  busy.value = true
  error.value = null
  try {
    await adminCall(() => api.PATCH('/admin/features/{feature}', { params: { path: { feature: form.feature } }, body: { ...body.value!, reason: form.reason.trim() } }))
    useToast().success(t('rel.scheduled', { feature: w.name(form.feature) }))
    emit('done')
  } catch (e) {
    error.value = e instanceof ApiError ? w.explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic') : t('errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UiSheet v-model="open" :title="t('rel.schedule')" :dismissible="!busy">
    <form id="release-schedule" class="flex flex-col gap-4" @submit.prevent="save">
      <UiAlert v-if="failed" tone="danger">{{ t('states.error.list') }}</UiAlert>
      <UiSelect v-model="form.feature" :label="t('ff.cols.feature')" :options="featureOptions" :placeholder="t('rel.choose')" />
      <UiSelect v-model="form.state" :label="t('rel.who')" :options="stateOptions" />
      <fieldset v-if="form.state === 'plans'">
        <legend class="mb-2 font-medium">{{ t('ff.plans') }}</legend>
        <div class="grid grid-cols-2 gap-2.5"><UiCheckbox v-for="p in w.plans.value" :key="p.key" :model-value="form.plans.includes(p.key)" :label="w.plan(p.key)" @update:model-value="(on: boolean) => (form.plans = on ? [...form.plans, p.key] : form.plans.filter((x) => x !== p.key))" /></div>
      </fieldset>
      <UiInput v-if="hasPercent(form.state)" v-model="form.percent" :label="t('ff.steps.percent')" suffix="%" inputmode="numeric" dir="ltr" :error="percentOk ? undefined : t('ff.steps.percentInvalid', { p: '0%' })" />
      <HqDateTimeField v-model="form.at" :label="t('rel.newDate')" :hint="t('when.cairo')" :error="atError" />
      <FeatureImpact v-if="body" :effect="effect" :busy="previewing" :failed="previewFailed" :reason="why" />
      <div v-if="effect?.needs?.length || withNeeds" class="rounded-control border border-warning/40 bg-warning-bg p-3 text-warning">
        <p v-if="effect?.needs?.length">{{ t('ff.needsOff', { list: effect.needs.map((n) => t('ff.needsOffOne', { feature: w.name(n.feature ?? ''), n: w.num(n.workspaces) })).join(t('states.listSep')) }) }}</p>
        <UiCheckbox v-model="withNeeds" class="mt-2" :label="t('ff.withNeeds')" />
      </div>
      <UiTextarea v-model="form.reason" :label="t('actions.reason')" :hint="t('ff.save.reasonHint')" :rows="2" :maxlength="500" dir="auto" />
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      <p class="text-caption text-muted">{{ t('rel.stepsHint') }}</p>
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="busy" @click="open = false">{{ t('workspace.cancel') }}</UiButton>
      <UiButton type="submit" form="release-schedule" :loading="busy" :disabled="!ready">{{ t('rel.scheduleSave') }}</UiButton>
    </template>
  </UiSheet>
</template>
