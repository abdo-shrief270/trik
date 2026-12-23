<script setup lang="ts">
import type { Feature, FeatureChangeInput, FeatureState } from '~/utils/features'

/** Schedule a release (H24): which feature, who gets it, how much of it and when, with the count of workspaces it touches before it is saved. */
const props = defineProps<{ paused: boolean }>()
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
const percent = computed(() => toWesternDigits(form.percent).trim())
const percentOk = computed(() => !hasPercent(form.state) || (/^\d{1,3}$/.test(percent.value) && Number(percent.value) >= 1 && Number(percent.value) <= 100))
const body = computed<FeatureChangeInput | null>(() => {
  if (!form.feature || !at.value || atError.value || !percentOk.value || (form.state === 'plans' && !form.plans.length)) return null
  return { state: form.state, at: at.value, ...(form.state === 'plans' ? { plans: [...form.plans] } : {}), ...(hasPercent(form.state) ? { percent: Number(percent.value) } : {}), ...(withNeeds.value ? { with_needs: true } : {}) }
})
const effect = useFeaturePreview(() => (body.value ? JSON.stringify([form.feature, body.value]) : null), () => adminCall(() => api.POST('/admin/features/{feature}/preview', { params: { path: { feature: form.feature } }, body: body.value! })), w.explain)
/** A date that waits: the feature is paused, or everything is. */
const waits = computed(() => (features.value.find((f) => f.feature === form.feature)?.paused_at ? t('ff.save.held') : props.paused ? t('ff.save.heldAll') : ''))
const busy = ref(false)
const error = ref<string | null>(null)
const ready = computed(() => !!body.value && effect.ready.value && form.reason.trim().length >= 3 && (!effect.effect.value?.needs?.length || withNeeds.value))
async function save() {
  if (!ready.value || busy.value) return
  busy.value = true
  error.value = null
  const args = { params: { path: { feature: form.feature } }, body: { ...body.value!, reason: form.reason.trim(), expected_version: features.value.find((f) => f.feature === form.feature)?.version } }
  try {
    try {
      if (!(await effect.confirm())) return void (error.value = t('ff.effect.moved'))
    } catch (e) {
      return void (error.value = (e instanceof ApiError ? w.explain(e.problem) ?? e.problem.detail : null) ?? t('ff.effect.failed'))
    }
    await adminCall(() => api.PATCH('/admin/features/{feature}', args))
    useToast().success(t('rel.scheduled', { feature: w.name(args.params.path.feature) }))
    emit('done')
  } catch (e) {
    // changed since the list was read: the next press is about the feature as it is now
    const now = e instanceof ApiError ? featureNow(e.problem) : null
    if (now) features.value = features.value.map((f) => (f.feature === now.feature ? { ...f, ...now } : f))
    if (e instanceof ApiError && (e.status === 0 || e.status >= 500)) error.value = t('actions.unsure')
    else error.value = e instanceof ApiError ? w.explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic') : t('errors.generic')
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
      <template v-if="body">
        <FeatureImpact :effect="effect.effect.value" :busy="effect.busy.value" :failed="effect.failed.value" :reason="effect.why.value" @again="effect.again()" />
        <FeatureNeeds v-model="withNeeds" :effect="effect.effect.value" />
        <p v-if="waits" class="text-caption text-warning">{{ waits }}</p>
      </template>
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
